<?php
/**
 * HOMM Social Feed plugin for Craft CMS 3.x
 *
 * HOMM Social Feed Adapter for Juicer
 *
 * @link      https://github.com/HOMMinteractive
 * @copyright Copyright (c) 2021 Benjamin Ammann
 */

namespace homm\hommsocialfeed\services;

use Craft;
use craft\base\Component;
use craft\helpers\StringHelper;
use homm\hommsocialfeed\api\JuicerClient;
use homm\hommsocialfeed\elements\SocialFeed;

/**
 * @author    Benjamin Ammann
 * @package   HOMMSocialFeed
 * @since     0.0.1
 */
class SocialFeedService extends Component
{
    // Public Methods
    // =========================================================================

    /**
     * Update attributes of a specific feed and validate them
     *
     * @return bool|null
     */
    public function update(SocialFeed $socialFeed, $attributes = [])
    {
        if (empty($attributes)) {
            return null;
        }

        foreach ($attributes as $attribute => $value) {
            $socialFeed->{$attribute} = $value;
        }

        if (!$socialFeed->validate()) {
            return false;
        }

        return Craft::$app->elements->saveElement($socialFeed);
    }

    /**
     * Insert new feeds, update existing, delete non existing
     *
     * @return array|true
     */
    public function fetch()
    {
        $client = new JuicerClient();
        $response = $client->getSocialFeeds();
        $posts = json_decode($response->getBody())->posts->items; // TODO: extend the Guzzle ResponseInterface

        $errors = [];
        $savedIds = [];
        $socialFeeds = [];
        foreach (SocialFeed::find()->status(null)->where(['feedId' => array_column($posts, 'id')])->all() as $existing) {
            $socialFeeds[$existing->feedId] = $existing;
        }

        foreach ($posts as $post) {
            $socialFeed = $socialFeeds[$post->id] ?? new SocialFeed();

            $attributes = [
                'feedId' => $post->id,
                'feedDateCreated' => date('Y-m-d H:i:s', strtotime($post->external_created_at)),
                'feedUrl' => $post->full_url,
                'externalUrl' => $post->external,
                'source' => $post->source->source,
                'sourceOptions' => $post->source->options,
                'message' => StringHelper::encodeMb4($post->message),
                'likeCount' => $post->like_count,
                'image' => $post->image,
                'additionalPhotos' => $post->additional_photos,
                'video' => $post->video ?? null,
                'posterName' => $post->poster_name,
            ];

            // Saving an element invalidates the cache of every page that shows it (e.g. Blitz), so skip unchanged posts.
            if ($socialFeed->id && !$this->hasChanged($socialFeed, $attributes)) {
                continue;
            }

            if (!$this->update($socialFeed, $attributes)) {
                $errors[$socialFeed->id] = $socialFeed->getErrors();
                Craft::error($errors[$socialFeed->id]);
                continue;
            }

            $savedIds[] = $socialFeed->id;
        }

        $this->refreshBlitz($savedIds);

        if (!empty($errors)) {
            return $errors;
        }

        return true;
    }

    /**
     * Whether any of the given attributes differs from the stored element.
     */
    private function hasChanged(SocialFeed $socialFeed, array $attributes): bool
    {
        foreach ($attributes as $attribute => $value) {
            if ($this->normalize($socialFeed->{$attribute}) !== $this->normalize($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Brings stored and fetched values (strings from the database, numbers or objects from the API) to one comparable form.
     */
    private function normalize(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_array($value) || is_object($value)) {
            return json_encode($value);
        }

        return (string)$value;
    }

    /**
     * Refreshes the Blitz cache of the pages that show the given posts.
     *
     * Blitz does not notice these saves (the posts are set as plain properties, not as dirty attributes), so a full
     * `blitz/cache/refresh` cron job was needed. Refreshing only the changed posts is enough and does nothing when the
     * update changed nothing.
     *
     * @param int[] $elementIds
     */
    private function refreshBlitz(array $elementIds): void
    {
        $blitz = \putyourlightson\blitz\Blitz::class;
        if (empty($elementIds) || !class_exists($blitz) || $blitz::$plugin === null) {
            return;
        }

        $blitz::$plugin->refreshCache->addElementIds(SocialFeed::class, $elementIds);
    }
}
