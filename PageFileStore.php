<?php
declare(strict_types=1);

/**
 * 固定ページの本文ファイルの読み書き
 *
 * - 本文は {dir}/{slug}.html に UTF-8・改行 LF で 1 ページ 1 ファイル置く（中身は本文だけ。メタ情報は DB）
 * - ファイル名はスラッグだけから作る。スラッグは英小文字・数字・-・_ だけなので、/ や .. でフォルダの外に出られない
 * - 書き込みは同じフォルダの一時ファイルに書いてから rename() で置き換える（途中で止まっても壊れたファイルが残らない）
 * - 上書きする前の本文は _history/ に、削除したページの本文は _trash/ に移す（本体のバックアップは DB だけのため）
 * - 先頭が英数字でない名前（_history・_trash・.tmp など）はスラッグと重ならない
 */
final class PageFileStore
{
    /** スラッグ（＝ファイル名の拡張子より前）：半角英小文字・数字・-・_ で 100 文字以内（先頭は英数字） */
    public const SLUG_PATTERN = '/^[a-z0-9][a-z0-9_\-]{0,99}$/';

    /** 読み込む本文の上限（バイト） */
    public const MAX_BYTES = 1_000_000;

    /** 1 ページあたりに残す変更前の本文の数 */
    private const HISTORY_KEEP = 10;

    public function __construct(public readonly string $dir)
    {
    }

    /** 本文ファイルのパス。スラッグが正しくなければ例外（ここを通さずにパスを作らない） */
    public function path(string $slug): string
    {
        if (!preg_match(self::SLUG_PATTERN, $slug)) {
            throw new InvalidArgumentException('スラッグが正しくありません。');
        }
        return $this->dir . '/' . $slug . '.html';
    }

    public function exists(string $slug): bool
    {
        return is_file($this->path($slug));
    }

    /**
     * 本文を読む。ファイルが無ければ null。大きすぎるときは例外
     * サーバー上のエディターで編集したときのために、BOM を外して改行を LF にそろえる
     */
    public function read(string $slug): ?string
    {
        $file = $this->path($slug);
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return null;
        }
        if ((int) filesize($file) > self::MAX_BYTES) {
            throw new RuntimeException('本文のファイルが大きすぎます（' . self::MAX_BYTES . ' バイトまで）。');
        }
        $s = file_get_contents($file);
        if ($s === false) {
            throw new RuntimeException('本文のファイルを読めません。');
        }
        if (str_starts_with($s, "\xEF\xBB\xBF")) {
            $s = substr($s, 3);
        }
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');   // 不正なバイトを置き換える
        }
        return str_replace(["\r\n", "\r"], "\n", $s);
    }

    /** 本文の指紋（編集中にサーバー上で書き換えられていないかの確認用）。ファイルが無ければ '' */
    public function hash(string $slug): string
    {
        $file = $this->path($slug);
        clearstatcache(true, $file);
        return is_file($file) ? (string) sha1_file($file) : '';
    }

    /** 最終更新日時（UNIX 時刻）。ファイルが無ければ null */
    public function mtime(string $slug): ?int
    {
        $file = $this->path($slug);
        clearstatcache(true, $file);
        return is_file($file) ? (int) filemtime($file) : null;
    }

    /** 本文を書く（一時ファイル → rename のアトミックな置き換え）。内容が変わるときは前の本文を _history/ に残す */
    public function write(string $slug, string $content): void
    {
        $file = $this->path($slug);
        $this->ensureDir();
        if (is_file($file)) {
            if (file_get_contents($file) === $content) {
                return;
            }
            $this->keep($slug, $file, '_history');
            $this->prune($slug);
        }
        $tmp = $this->dir . '/.' . $slug . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($tmp, $content, LOCK_EX) !== strlen($content)) {
            @unlink($tmp);
            throw new RuntimeException('本文のファイルを書き込めません: ' . $this->dir);
        }
        @chmod($tmp, 0660);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('本文のファイルを置き換えられません: ' . $file);
        }
    }

    /**
     * スラッグを変えたときにファイルの名前を変える。
     * 移動先に（DB に無い）古いファイルがあれば、上書きせず _trash/ に移してから変える
     */
    public function rename(string $from, string $to): void
    {
        $src = $this->path($from);
        $dest = $this->path($to);
        if ($from === $to || !is_file($src)) {
            return;
        }
        if (is_file($dest)) {
            $this->keep($to, $dest, '_trash', true);
        }
        if (!@rename($src, $dest)) {
            throw new RuntimeException('本文のファイルの名前を変えられません: ' . $src);
        }
    }

    /** ページを削除したとき：本文のファイルを _trash/ に移す（消さない） */
    public function trash(string $slug): void
    {
        $file = $this->path($slug);
        if (is_file($file)) {
            $this->keep($slug, $file, '_trash', true);
        }
    }

    /** フォルダにあるスラッグの形のファイル（{slug}.html）のスラッグ一覧 */
    public function slugs(): array
    {
        $out = [];
        foreach (glob($this->dir . '/*.html') ?: [] as $f) {
            $slug = basename($f, '.html');
            if (preg_match(self::SLUG_PATTERN, $slug) && is_file($f)) {
                $out[] = $slug;
            }
        }
        sort($out);
        return $out;
    }

    /** 表示用のパス（本体のフォルダからの相対パス。外なら絶対パス） */
    public function displayPath(string $slug = ''): string
    {
        $p = $slug === '' ? $this->dir . '/' : $this->path($slug);
        $root = str_replace('\\', '/', dirname(DATA, 2)) . '/';
        $p = str_replace('\\', '/', $p);
        return str_starts_with($p, $root) ? substr($p, strlen($root)) : $p;
    }

    /** フォルダを作る。Apache 向けに .htaccess（Require all denied）も置く（include/ の .htaccess の保険） */
    public function ensureDir(): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0770, true) && !is_dir($this->dir)) {
            throw new RuntimeException('本文のフォルダを作成できません: ' . $this->dir);
        }
        $ht = $this->dir . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "# 固定ページの本文。Web から直接取得させない\nRequire all denied\n");
        }
    }

    /** ファイルを $sub/{slug}.{日時}.html にコピー（$move なら移動）する */
    private function keep(string $slug, string $file, string $sub, bool $move = false): void
    {
        $dir = $this->dir . '/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('フォルダを作成できません: ' . $dir);
        }
        $dest = $dir . '/' . $slug . '.' . date('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.html';
        $ok = $move ? @rename($file, $dest) : @copy($file, $dest);
        if (!$ok) {
            throw new RuntimeException('本文のファイルを ' . $sub . ' に残せません: ' . $file);
        }
    }

    /** _history/ の古いものを消す（ページごとに新しい HISTORY_KEEP 個だけ残す） */
    private function prune(string $slug): void
    {
        $files = glob($this->dir . '/_history/' . $slug . '.*.html') ?: [];
        // {slug}.{8 桁}-{6 桁}-{4 桁}.html の形だけ（ほかのスラッグの前方一致を除く）
        $files = array_values(array_filter($files, fn($f) => preg_match('/^' . preg_quote($slug, '/') . '\.\d{8}-\d{6}-[0-9a-f]{4}\.html$/', basename($f))));
        sort($files);
        foreach (array_slice($files, 0, max(0, count($files) - self::HISTORY_KEEP)) as $f) {
            @unlink($f);
        }
    }
}
