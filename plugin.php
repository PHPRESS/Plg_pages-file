<?php
/**
 * プラグイン：固定ページ（ファイル保存）
 *
 * - 固定ページプラグイン（pages）と同じ機能で、本文を DB ではなくファイル（include/data/plugins/pages-file/{スラッグ}.html）に保存する
 * - 本文はパースもサニタイズもせず、ファイルの HTML をそのまま出力する（そのため管理画面は管理者だけ）
 * - タイトル・スラッグ・表示順・公開/非公開・表示するロール・メニューに表示は DB（plg_pages_file_pages）に置く
 * - /fpage/{スラッグ}（設定で直下の /{スラッグ}）で表示。トップページにもできる。pages と同時に有効にできる
 */
declare(strict_types=1);

return [
    'name'        => '固定ページ（ファイル保存）',
    'version'     => '1.0.0',
    'description' => '固定ページを作成します。本文は HTML のままファイルに保存してそのまま表示するので、サーバー上で直接編集することもできます。/fpage/{スラッグ} で表示します。',
    'author'      => 'ISTweak',

    'install' => static function (PluginApi $api): void {
        $t = $api->table('pages');
        $api->db()->exec("
            CREATE TABLE IF NOT EXISTS $t (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                title        TEXT    NOT NULL,
                slug         TEXT    NOT NULL UNIQUE,
                sort_order   INTEGER NOT NULL DEFAULT 0,
                is_published INTEGER NOT NULL DEFAULT 1,
                show_in_nav  INTEGER NOT NULL DEFAULT 0,
                view_role    TEXT    NOT NULL DEFAULT 'public',
                author_id    INTEGER,
                created_at   TEXT    NOT NULL,
                updated_at   TEXT    NOT NULL
            );
            CREATE INDEX IF NOT EXISTS {$t}_order ON $t (is_published, sort_order, id);
        ");
        require_once __DIR__ . '/PageFileStore.php';
        require_once __DIR__ . '/PagesFilePlugin.php';
        PagesFilePlugin::store($api)->ensureDir();
    },

    'boot' => static function (PluginApi $api): void {
        require_once __DIR__ . '/PageFileStore.php';
        require_once __DIR__ . '/PagesFilePlugin.php';
        (new PagesFilePlugin($api))->register();
    },
];
