<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Examples\SyntheticApp;

use GouveaTech\DataLayer\Connection;
use GouveaTech\Persistence\Schema\Blueprint;
use GouveaTech\Persistence\Schema\SchemaBuilder;

/** The application schema, built with the official SchemaBuilder on any of the three dialects. */
final class NotesSchema
{
    public const TABLES = ['notes'];

    public static function create(Connection $connection): void
    {
        (new SchemaBuilder($connection))->create('notes', static function (Blueprint $table): void {
            $table->id();
            $table->bigInteger('tenant_id');
            $table->string('author_id', 64);
            $table->string('title', 120);
            $table->text('body');
            $table->index('tenant_id');
        });
    }
}
