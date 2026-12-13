<?php

namespace App\Services;

class WhatsappReferralPreviewResolver
{
    public function forPayload(mixed $payload): ?array
    {
        $payload = $this->payloadArray($payload);
        if ($payload === []) {
            return null;
        }

        $existingPreview = data_get($payload, 'referral_preview');
        if (is_array($existingPreview) && $this->hasUsefulPreview($existingPreview)) {
            return $existingPreview;
        }

        $referral = $this->firstReferralNode($payload);
        if (! $referral) {
            return null;
        }

        $preview = [
            'source_type' => $this->firstString($referral, ['source_type', 'type', 'platform']),
            'source_url' => $this->firstString($referral, ['source_url', 'url', 'link', 'source.link']),
            'title' => $this->firstString($referral, ['headline', 'title', 'ad_title', 'source.title']),
            'headline' => $this->firstString($referral, ['headline', 'title', 'ad_title', 'source.title']),
            'body' => $this->firstString($referral, ['body', 'description', 'ad_body', 'source.description']),
            'description' => $this->firstString($referral, ['body', 'description', 'ad_body', 'source.description']),
            'media_url' => $this->firstString($referral, ['media_url', 'image_url', 'thumbnail_url', 'source.image_url']),
            'thumbnail_url' => $this->firstString($referral, ['thumbnail_url', 'image_url', 'media_url', 'source.thumbnail_url']),
            'ad_id' => $this->firstString($referral, ['source_id', 'ad_id', 'ad.id']),
            'source_id' => $this->firstString($referral, ['source_id', 'ad_id', 'ad.id']),
            'ctwa_clid' => $this->firstString($referral, ['ctwa_clid', 'ctwa_clid_v2']),
            'raw_referral' => $referral,
        ];

        $preview = array_filter($preview, fn (mixed $value): bool => $value !== null && $value !== '');

        return count($preview) > 1 ? $preview : null;
    }

    public function originalBody(mixed $payload, ?string $storedBody = null): ?string
    {
        $payload = $this->payloadArray($payload);
        foreach ([
            'original_body',
            'message.text.body',
            'text.body',
            'message.body',
            'body',
            'message.conversation',
        ] as $path) {
            $value = data_get($payload, $path);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return is_string($storedBody) && trim($storedBody) !== '' ? trim($storedBody) : null;
    }

    private function payloadArray(mixed $payload): array
    {
        if (is_array($payload)) {
            return $payload;
        }

        $decoded = json_decode((string) $payload, true);
        if (is_string($decoded)) {
            $decoded = json_decode($decoded, true);
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function firstReferralNode(array $payload): ?array
    {
        $candidates = [
            data_get($payload, 'referral'),
            data_get($payload, 'message.referral'),
            data_get($payload, 'context.referral'),
            data_get($payload, 'message.context.referral'),
        ];

        foreach ($candidates as $candidate) {
            if (is_array($candidate)) {
                return $candidate;
            }
        }

        $found = null;
        $walk = function (mixed $node) use (&$walk, &$found): void {
            if ($found !== null || ! is_array($node)) {
                return;
            }
            if (isset($node['referral']) && is_array($node['referral'])) {
                $found = $node['referral'];
                return;
            }
            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($payload);

        return $found;
    }

    private function firstString(array $payload, array $paths): ?string
    {
        foreach ($paths as $path) {
            $value = data_get($payload, $path);
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }

    private function hasUsefulPreview(array $preview): bool
    {
        foreach (['source_url', 'title', 'headline', 'body', 'description', 'media_url', 'thumbnail_url', 'ad_id', 'source_id'] as $key) {
            if (isset($preview[$key]) && trim((string) $preview[$key]) !== '') {
                return true;
            }
        }

        return false;
    }
}
