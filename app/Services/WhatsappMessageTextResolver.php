<?php

namespace App\Services;

use App\Models\WhatsappMessage;

class WhatsappMessageTextResolver
{
    private const PLACEHOLDER_PATTERN = '/^\[(?:unsupported|message|image|photo|document|audio|voice|video|sticker|location|contact|contacts)\]$/i';

    public function forModel(WhatsappMessage $message): string
    {
        return $this->resolve(
            $this->payloadArray($message->payload),
            $message->body,
            $message->caption,
            $message->message_type,
        );
    }

    public function resolve(array $payload, ?string $storedBody = null, ?string $storedCaption = null, ?string $storedType = null): string
    {
        $nodes = $this->messageNodes($payload);
        $paths = [
            'text.body',
            'body',
            'message.body',
            'caption',
            'image.caption',
            'video.caption',
            'document.caption',
            'button.text',
            'interactive.button_reply.title',
            'interactive.list_reply.title',
            'message.conversation',
        ];

        foreach ($paths as $path) {
            foreach ($nodes as $node) {
                $candidate = data_get($node, $path);
                if ($this->isDisplayText($candidate)) {
                    return trim((string) $candidate);
                }
            }
        }

        foreach ($nodes as $node) {
            if ($this->isDisplayText($node['text'] ?? null)) {
                return trim((string) $node['text']);
            }
        }

        foreach ([$storedBody, $storedCaption] as $candidate) {
            if ($this->isDisplayText($candidate)) {
                return trim((string) $candidate);
            }
        }

        $errorCode = $this->errorCode($payload);
        if ($errorCode === 131060) {
            return '[Message unavailable from WhatsApp]';
        }
        if ($errorCode === 131051) {
            return '[Unsupported WhatsApp message]';
        }

        return $this->friendlyLabel($this->detectType($nodes, $storedType));
    }

    public function isPlaceholder(?string $value): bool
    {
        $value = trim((string) $value);

        return $value === '' || preg_match(self::PLACEHOLDER_PATTERN, $value) === 1;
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

    private function messageNodes(array $payload): array
    {
        $nodes = [];
        $seen = [];
        $add = function (array $node) use (&$nodes, &$seen): void {
            $key = md5(json_encode($node));
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $nodes[] = $node;
            }
        };

        if (isset($payload['message']) && is_array($payload['message'])) {
            $add($payload['message']);
        }
        $add($payload);

        $walk = function (mixed $node) use (&$walk, $add): void {
            if (! is_array($node)) {
                return;
            }

            if ($this->looksLikeMessage($node)) {
                $add($node);
            }

            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($payload);

        return $nodes;
    }

    private function looksLikeMessage(array $node): bool
    {
        foreach (['text', 'body', 'message', 'caption', 'image', 'video', 'audio', 'voice', 'document', 'sticker', 'location', 'contact', 'contacts', 'button', 'interactive', 'reaction', 'type', 'message_type'] as $key) {
            if (array_key_exists($key, $node)) {
                return true;
            }
        }

        return false;
    }

    private function isDisplayText(mixed $value): bool
    {
        return is_string($value) && ! $this->isPlaceholder($value);
    }

    private function detectType(array $nodes, ?string $storedType): string
    {
        foreach ($nodes as $node) {
            foreach (['type', 'message_type'] as $key) {
                if (is_string($node[$key] ?? null) && trim($node[$key]) !== '') {
                    return strtolower(trim($node[$key]));
                }
            }

            foreach (['image', 'document', 'audio', 'voice', 'video', 'sticker', 'location', 'contact', 'contacts', 'reaction'] as $type) {
                if (array_key_exists($type, $node)) {
                    return $type;
                }
            }
        }

        return strtolower(trim((string) $storedType));
    }

    private function friendlyLabel(string $type): string
    {
        return match ($type) {
            'image', 'photo' => '[Photo]',
            'document' => '[Document]',
            'audio', 'voice', 'ptt' => '[Audio]',
            'video' => '[Video]',
            'media_placeholder' => '[Media]',
            'sticker' => '[Sticker]',
            'location' => '[Location]',
            'contact', 'contacts' => '[Contact card]',
            'button', 'interactive' => '[Interactive reply]',
            'reaction' => '[Reaction]',
            default => $type !== '' ? '[Unsupported WhatsApp message: '.$type.']' : '[Unsupported WhatsApp message]',
        };
    }

    private function errorCode(array $payload): ?int
    {
        $code = null;
        $walk = function (mixed $node) use (&$walk, &$code): void {
            if ($code !== null || ! is_array($node)) {
                return;
            }

            if (isset($node['code']) && is_numeric($node['code'])) {
                $candidate = (int) $node['code'];
                if (in_array($candidate, [131051, 131060], true)) {
                    $code = $candidate;
                    return;
                }
            }

            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($payload);

        return $code;
    }
}
