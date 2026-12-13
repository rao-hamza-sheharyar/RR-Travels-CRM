<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use RuntimeException;

final class CrmNightLockState
{
    public const TZ = 'Asia/Karachi';

    private string $path;

    public function __construct(?string $path = null)
    {
        $this->path = $path
            ?? storage_path('app/crm-night-lock.json');
    }

    private function timestamp(CarbonImmutable $date): string
    {
        return $date->setTimezone(self::TZ)
            ->format('Y-m-d\TH:i:s.uP');
    }

    private function parseTime(mixed $value): ?CarbonImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)
                ->setTimezone(self::TZ);
        } catch (\Throwable) {
            return null;
        }
    }

    private function read(): ?array
    {
        if (!is_file($this->path) || !is_readable($this->path)) {
            return null;
        }

        $state = json_decode(
            (string) file_get_contents($this->path),
            true
        );

        if (
            !is_array($state)
            || ($state['version'] ?? null) !== 1
            || !$this->parseTime($state['last_opened_at'] ?? null)
        ) {
            return null;
        }

        return $state;
    }

    public function isInitialized(): bool
    {
        return $this->read() !== null;
    }

    public function isLockedAt(?CarbonImmutable $now = null): bool
    {
        $state = $this->read();

        // Invalid or missing state fails closed.
        if ($state === null) {
            return true;
        }

        $now = ($now ?? CarbonImmutable::now(self::TZ))
            ->setTimezone(self::TZ);

        $opened = $this->parseTime(
            $state['last_opened_at']
        );

        $closed = $this->parseTime(
            $state['last_closed_at'] ?? null
        );

        $cutoff = $now->startOfDay()->setTime(22, 0, 0);

        if ($now->lessThan($cutoff)) {
            $cutoff = $cutoff->subDay();
        }

        // Every day's 10 PM cutoff applies automatically,
        // even if the Laravel scheduler is not running.
        return $cutoff->greaterThan($opened)
            || (
                $closed !== null
                && $closed->greaterThan($opened)
            );
    }

    private function write(array $state): void
    {
        $folder = dirname($this->path);

        if (!is_dir($folder)) {
            throw new RuntimeException(
                'Night lock state directory missing'
            );
        }

        $temporary = tempnam($folder, '.night-lock-');

        if ($temporary === false) {
            throw new RuntimeException(
                'Cannot create temporary state'
            );
        }

        try {
            $json = json_encode(
                $state,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
                    | JSON_THROW_ON_ERROR
            );

            if (file_put_contents($temporary, $json . "\n") === false) {
                throw new RuntimeException(
                    'Cannot write night lock state'
                );
            }

            chmod($temporary, 0644);

            if (!rename($temporary, $this->path)) {
                throw new RuntimeException(
                    'Cannot replace night lock state'
                );
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public function initialize(CarbonImmutable $now): void
    {
        if (file_exists($this->path)) {
            throw new RuntimeException(
                'Night lock is already initialized'
            );
        }

        $now = $now->setTimezone(self::TZ);

        // If installed after 10 PM, start locked.
        $opened = $now->hour >= 22
            ? $now->startOfDay()
            : $now;

        $this->write([
            'version' => 1,
            'last_opened_at' => $this->timestamp($opened),
            'last_closed_at' => null,
        ]);
    }

    public function open(CarbonImmutable $now): void
    {
        $state = $this->read();

        if ($state === null) {
            throw new RuntimeException(
                'Night lock is not initialized'
            );
        }

        $state['last_opened_at'] = $this->timestamp($now);

        $this->write($state);
    }

    public function close(CarbonImmutable $now): void
    {
        $state = $this->read();

        if ($state === null) {
            throw new RuntimeException(
                'Night lock is not initialized'
            );
        }

        $state['last_closed_at'] = $this->timestamp($now);

        $this->write($state);
    }
}
