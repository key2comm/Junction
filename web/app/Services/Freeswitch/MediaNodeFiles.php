<?php

namespace App\Services\Freeswitch;

use Illuminate\Support\Facades\DB;

/**
 * The files media nodes keep the same as this server's: vendor gateways
 * ("gateway/<name>.xml", from GatewaySync) and STIR/SHAKEN ("stir/<file>",
 * from StirShaken). They're published in the database (media_node_files), and
 * each media node's FreeSWITCH reads them through softswitch_node_files()
 * (node_sync.lua) and reloads what changed. Without media nodes the table
 * stays empty.
 */
class MediaNodeFiles
{
    public const KINDS = ['gateway', 'stir'];

    /**
     * Make $files the published files of one kind (adding, changing and
     * removing rows; unchanged ones are left alone).
     *
     * @param  array<string, string>  $files  file name (under the kind) => content
     * @return array{written: int, removed: int}
     */
    public static function publish(string $kind, array $files): array
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException("Unknown media node file kind '{$kind}'.");
        }
        if (FreeswitchNodes::media() === []) {
            $files = [];
        }

        return DB::transaction(function () use ($kind, $files) {
            $current = DB::table('media_node_files')->where('name', 'like', "{$kind}/%")->pluck('content', 'name');
            $written = 0;
            foreach ($files as $rel => $content) {
                $name = "{$kind}/{$rel}";
                if (($current[$name] ?? null) !== $content) {
                    DB::table('media_node_files')->upsert([['name' => $name, 'content' => $content, 'updated_at' => now()]], ['name'], ['content', 'updated_at']);
                    $written++;
                }
            }
            $gone = $current->keys()->diff(array_map(fn ($rel) => "{$kind}/{$rel}", array_keys($files)))->values()->all();
            if ($gone !== []) {
                DB::table('media_node_files')->whereIn('name', $gone)->delete();
            }

            return ['written' => $written, 'removed' => count($gone)];
        });
    }
}
