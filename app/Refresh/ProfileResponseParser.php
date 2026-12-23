<?php

namespace App\Refresh;

use JsonException;
use stdClass;

/**
 * Validates a response body BEFORE anything is written. Pure function of the body (plus the text caps).
 *
 * `likes` may sit at the top level (old format) or inside `profile` (new format). If both exist they
 * must agree: two different numbers mean we cannot know which one is true, so nothing is stored.
 * `likes` and `revision` must be non-negative integers, as a JSON integer or as digit-only text.
 */
class ProfileResponseParser
{
    private const MAX_DEPTH = 8;

    /** Public fields that are stored; anything else in the response is dropped. */
    private const COUNT_FIELDS = ['posts_count', 'photos_count', 'videos_count'];

    /** @throws InvalidProfileResponse */
    public function parse(string $body): ParsedProfile
    {
        try {
            $data = json_decode($body, false, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidProfileResponse(FailureReason::InvalidNotObject);
        }

        if (! $data instanceof stdClass) {
            throw new InvalidProfileResponse(FailureReason::InvalidNotObject);
        }

        $profile = ($data->profile ?? null) instanceof stdClass ? $data->profile : null;

        return new ParsedProfile(
            likes: $this->likes($data, $profile),
            revision: $this->revision($data),
            details: $this->details($profile ?? $data),
        );
    }

    private function likes(stdClass $data, ?stdClass $profile): int
    {
        $found = [];
        foreach ([$data, $profile] as $source) {
            if ($source !== null && property_exists($source, 'likes')) {
                $value = $this->nonNegativeInt($source->likes);
                if ($value === null) {
                    throw new InvalidProfileResponse(FailureReason::InvalidLikes);
                }
                $found[] = $value;
            }
        }

        if ($found === []) {
            throw new InvalidProfileResponse(FailureReason::InvalidMissingLikes);
        }
        if (count(array_unique($found)) > 1) {
            throw new InvalidProfileResponse(FailureReason::InvalidConflictingLikes);
        }

        return $found[0];
    }

    private function revision(stdClass $data): int
    {
        $value = property_exists($data, 'revision') ? $this->nonNegativeInt($data->revision) : null;

        return $value ?? throw new InvalidProfileResponse(FailureReason::InvalidRevision);
    }

    /** @return array<string, int|string> */
    private function details(stdClass $source): array
    {
        $details = [];

        foreach (['name' => 'name_max', 'about' => 'about_max'] as $field => $capKey) {
            if (isset($source->$field) && is_string($source->$field)) {
                $details[$field] = mb_substr($source->$field, 0, (int) config('fansapi.details.'.$capKey));
            }
        }

        foreach (self::COUNT_FIELDS as $field) {
            $count = property_exists($source, $field) ? $this->nonNegativeInt($source->$field) : null;
            if ($count !== null) {
                $details[$field] = $count;
            }
        }

        return $details;
    }

    /** A JSON integer or digit-only text, never negative and never above PHP_INT_MAX (the bigint limit). */
    private function nonNegativeInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $digits = ltrim($value, '0');
            $result = filter_var($digits === '' ? '0' : $digits, FILTER_VALIDATE_INT);

            return $result === false ? null : $result;
        }

        return null;
    }
}
