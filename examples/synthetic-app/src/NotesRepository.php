<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Examples\SyntheticApp;

use GouveaTech\DataLayer\Connection;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Persistence\Connection\ConnectionRegistry;

/** Tenant-scoped persistence of notes through the request's ConnectionRegistry. */
final class NotesRepository
{
    public function __construct(private readonly ConnectionRegistry $connections)
    {
    }

    /** @return list<array<string, mixed>> */
    public function forTenant(TenantId $tenant): array
    {
        return $this->connections->connection()->table('notes')
            ->select('id', 'tenant_id', 'author_id', 'title', 'body')
            ->where('tenant_id', '=', (int) $tenant->value())
            ->orderBy('id')
            ->get();
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->connections->connection()->table('notes')
            ->select('id', 'tenant_id', 'author_id', 'title', 'body')
            ->where('id', '=', $id)
            ->first();
    }

    /**
     * Insert in a transaction (a savepoint when a test transaction is open) and run `$afterCommit` only once the
     * outermost transaction commits.
     *
     * @param callable(int): void $afterCommit
     * @return array{id: int, tenant_id: int, author_id: string, title: string, body: string}
     */
    public function create(TenantId $tenant, string $authorId, string $title, string $body, callable $afterCommit): array
    {
        $transactions = $this->connections->transactions();

        return $transactions->transaction(static function (Connection $connection) use ($transactions, $tenant, $authorId, $title, $body, $afterCommit): array {
            $row = ['tenant_id' => (int) $tenant->value(), 'author_id' => $authorId, 'title' => $title, 'body' => $body];
            $id = (int) $connection->table('notes')->insertGetId($row);
            $transactions->afterCommit(static function () use ($afterCommit, $id): void {
                $afterCommit($id);
            });

            return ['id' => $id] + $row;
        });
    }
}
