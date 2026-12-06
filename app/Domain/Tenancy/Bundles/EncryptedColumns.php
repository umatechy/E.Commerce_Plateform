<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Bundles;

use Illuminate\Database\Eloquent\Model;
use ReflectionClass;

/**
 * ADR-006 §3.4 — the columns stored encrypted with the installation's
 * APP_KEY (Eloquent "encrypted" casts). A bundle carries them decrypted,
 * inside its own encryption, and the import encrypts them again with the
 * new installation's key, so payment, courier and messaging accounts keep
 * working without being entered again.
 *
 * Read from the models themselves, so a column encrypted later is found
 * without anyone remembering to list it.
 */
final class EncryptedColumns
{
    /** @var array<string, list<string>>|null */
    private static ?array $map = null;

    /** @return list<string> */
    public static function of(string $table): array
    {
        return self::map()[$table] ?? [];
    }

    /** @return array<string, list<string>> */
    public static function map(): array
    {
        if (self::$map !== null) {
            return self::$map;
        }

        $map = [];
        foreach (glob(app_path('Domain/*/Models/*.php')) ?: [] as $file) {
            $class = 'App\\Domain\\'.basename(dirname($file, 2)).'\\Models\\'.basename($file, '.php');
            if (! class_exists($class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract() || ! $reflection->isSubclassOf(Model::class)) {
                continue;
            }
            /** @var Model $model */
            $model = $reflection->newInstance();
            foreach ($model->getCasts() as $column => $cast) {
                if (str_starts_with($cast, 'encrypted')) {
                    $map[$model->getTable()][] = $column;
                }
            }
        }

        foreach ($map as $table => $columns) {
            $map[$table] = array_values(array_unique($columns));
        }

        return self::$map = $map;
    }
}
