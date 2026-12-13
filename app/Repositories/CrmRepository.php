<?php

namespace App\Repositories;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CrmRepository
{
    public function list(string $table, int $limit = 500): Collection
    {
        return DB::table($table)
            ->orderByDesc('updated_at')
            ->limit($limit)
            ->get();
    }

    public function find(string $table, int $id): ?array
    {
        $record = DB::table($table)->find($id);

        return $record ? (array) $record : null;
    }

    public function create(string $table, array $data): array
    {
        $now = now();
        $id = DB::table($table)->insertGetId([
            ...$data,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->find($table, $id) ?? [];
    }

    public function update(string $table, int $id, array $data): array
    {
        DB::table($table)->where('id', $id)->update([
            ...$data,
            'updated_at' => now(),
        ]);

        return $this->find($table, $id) ?? [];
    }

    public function delete(string $table, int $id): void
    {
        DB::table($table)->where('id', $id)->delete();
    }
}
