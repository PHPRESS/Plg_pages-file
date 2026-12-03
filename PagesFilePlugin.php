<?php
declare(strict_types=1);

/**
 * 固定ページ（ファイル保存）プラグインの本体
 *
 * 閲覧側   GET /fpage/{slug}          固定ページを表示（見られるロールをページごとに選べる。非公開のページは管理者だけ）
 *          GET /{slug}                「直下の URL」をオンにしたとき（/fpage/{slug} はこちらへ転送）
 *          GET /                      サイト設定でトップページに選んだとき（そのページの URL は / へ転送）
 * 管理画面 /admin/plugin/pages-file   一覧（?action=new で新規、?id={id} で編集。POST で保存・削除・ファイルの登録）
 *
 * 本文は PageFileStore（{dir}/{slug}.html）、それ以外の項目は DB（plg_pages_file_pages）。
 * 表示のたびにファイルを読むので、サーバー上でファイルを直接書き換えてもすぐ反映される。
 * 本文は整形もサニタイズもせず、ファイルの HTML をそのまま出力する（そのため管理画面は管理者だけが使える）。
 */
final class PagesFilePlugin
{
    public const SLUG_PATTERN = PageFileStore::SLUG_PATTERN;

    /** 閲覧側の URL の接頭辞（pages プラグインの /page/ とぶつからないように別の名前） */
    public const PREFIX = '/fpage/';

    /**
     * 管理画面を使えるロール（非公開のページもこのロールなら見られる）。
     * 本文をサニタイズせずにそのまま出すので、任意の HTML（<script> など）を書けるのと同じ。そのため管理者だけにする
     */
    private const ROLE = 'admin';

    /** 表示するロールの選択肢（値は PluginApi のアクセス権と同じ） */
    public const VIEW_ROLES = [
        'public' => '全員',
        'login'  => 'ログインした人（閲覧者以上）',
        'author' => '投稿者以上',
        'editor' => '編集者以上',
        'admin'  => '管理者のみ',
    ];

    private string $table;
    private PageFileStore $files;

    /** 直下の URL（/{slug}）で表示するか（設定 root_urls） */
    private static bool $rootUrls = false;

    /** トップページに選ばれているページの ID（無ければ 0） */
    private static int $frontId = 0;

    /** ビューから使う本文ファイルの窓口 */
    private static ?PageFileStore $store = null;

    public function __construct(private readonly PluginApi $api)
    {
        $this->table = $api->table('pages');
        $this->files = self::store($api);
    }

    /**
     * 本文ファイルの置き場所。既定は include/data/plugins/{ID}/（include/ ごと Web から見えない場所）。
     * config.php の 'plugins' => ['pages-file' => ['dir' => '...']] で変えられる（public/ の下にはしないこと）
     */
    public static function store(PluginApi $api): PageFileStore
    {
        $dir = (string) $api->config('dir', DATA . '/plugins/' . $api->id);
        return self::$store ??= new PageFileStore(rtrim(str_replace('\\', '/', $dir), '/'));
    }

    public static function files(): PageFileStore
    {
        return self::$store ?? throw new LogicException('PagesFilePlugin が起動していません。');
    }

    public function register(): void
    {
        $api = $this->api;

        self::$rootUrls = $api->setting('root_urls') === '1';
        $front = App::setting('front_page');
        $prefix = $api->frontPageKey('page-');
        self::$frontId = str_starts_with($front, $prefix) ? (int) substr($front, strlen($prefix)) : 0;

        $api->get(rtrim(self::PREFIX, '/') . '/{slug}', fn(string $slug) => $this->show($slug));
        if (self::$rootUrls) {
            // 本体やほかのプラグインのページに当たらなかった /{slug} を固定ページとして表示する
            $api->fallback(function (string $path): bool {
                if (!preg_match('#^/([a-z0-9][a-z0-9_\-]{0,99})$#', $path, $m) || self::otherPluginHas($m[1])) {
                    return false;
                }
                $page = $this->bySlug($m[1]);
                if ($page === null) {
                    return false;
                }
                $this->display($page);
            });
        }

        // トップページの候補（サイト設定 → トップページ）。公開中のページ
        foreach ($this->published() as $p) {
            $api->frontPage('page-' . (int) $p['id'], '「' . $p['title'] . '」', function () use ($p): void {
                $page = $this->bySlug((string) $p['slug']);
                if ($page !== null) {
                    $this->display($page, true);
                }
            });
        }

        $api->adminPage('', '固定ページ（ファイル）', fn() => $this->admin(), self::ROLE);

        // ヘッダーのメニュー（「メニューに表示」にした公開中のページ。表示するロールの人にだけ出る）
        foreach ($this->published() as $p) {
            if ((int) $p['show_in_nav'] === 1) {
                $api->navLink($p['title'], self::pathOf($p), self::viewRole($p));
            }
        }

        // サイドバー：見られる公開中のページの一覧
        $api->widget('固定ページ', function (): string {
            $pages = array_values(array_filter($this->published(), fn(array $p) => $this->api->can(self::viewRole($p))));
            return $pages ? $this->api->render('widget', ['pages' => $pages]) : '';
        }, 40);

        // ユーザーを削除したら、作成者の情報だけ外す（ページは残す）
        $api->onUserDeleted(function (array $user): void {
            db_exec("UPDATE {$this->table} SET author_id = NULL WHERE author_id = ?", [(int) $user['id']]);
        });
    }

    /**
     * 固定ページのパス（設置パスなし）。直下の URL がオンなら /{slug}。
     * ただし本体やほかのプラグインのページ、pages プラグインの直下の URL と重なるスラッグは /fpage/{slug} のまま
     */
    public static function path(string $slug): string
    {
        return (self::$rootUrls && !self::slugTaken($slug) ? '/' : self::PREFIX) . rawurlencode($slug);
    }

    /** ページの行からパス（トップページに選ばれているページは /） */
    public static function pathOf(array $page): string
    {
        return (int) $page['id'] === self::$frontId ? '/' : self::path((string) $page['slug']);
    }

    public static function rootUrls(): bool
    {
        return self::$rootUrls;
    }

    /** 直下の URL にしたとき、ほかのページと重なって表示できないスラッグか */
    public static function slugTaken(string $slug): bool
    {
        return Plugins::pathTaken('/' . $slug) || self::otherPluginHas($slug);
    }

    /**
     * pages プラグイン（DB 保存版）も直下の URL で同じスラッグを使っているか。
     * 直下の URL はどちらのプラグインが先に起動したかで決まってしまうので、重なるときは pages を優先する
     */
    public static function otherPluginHas(string $slug): bool
    {
        static $slugs = null;
        if ($slugs === null) {
            $slugs = [];
            if (Plugins::isActive('pages') && App::setting('plugin.pages.root_urls') === '1'
                && db_val("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'plg_pages_pages'")) {
                $slugs = array_flip(array_column(db_all('SELECT slug FROM plg_pages_pages'), 'slug'));
            }
        }
        return isset($slugs[$slug]);
    }

    /** ページの表示するロール（不明な値は安全側の「管理者のみ」にする） */
    public static function viewRole(array $page): string
    {
        $role = (string) ($page['view_role'] ?? 'public');
        return isset(self::VIEW_ROLES[$role]) ? $role : 'admin';
    }

    /** 公開中のページ（表示順） */
    private function published(): array
    {
        static $cache = null;
        return $cache ??= db_all(
            "SELECT id, title, slug, show_in_nav, view_role FROM {$this->table} WHERE is_published = 1 ORDER BY sort_order, id"
        );
    }

    /* ---------------------------------------------------------------
     * 閲覧側
     * --------------------------------------------------------------- */

    /** GET /fpage/{slug} */
    private function show(string $slug): void
    {
        if (!preg_match(self::SLUG_PATTERN, $slug)) {
            abort(404);
        }
        $page = $this->bySlug($slug) ?? abort(404);
        if ((self::$rootUrls && !self::slugTaken($slug)) || ((int) $page['id'] === self::$frontId && (int) $page['is_published'])) {
            // 直下の URL かトップページで表示する設定なので、そちらへ転送
            header('Location: ' . url(self::pathOf($page), $_GET), true, 301);
            exit;
        }
        $this->display($page);
    }

    private function bySlug(string $slug): ?array
    {
        return db_one(
            "SELECT p.*, u.display_name AS author_name FROM {$this->table} p LEFT JOIN users u ON u.id = p.author_id WHERE p.slug = ?",
            [$slug]
        );
    }

    /** ページを表示する。$asFront はトップページ（/）として表示するとき */
    private function display(array $page, bool $asFront = false): never
    {
        if (!$asFront && (int) $page['id'] === self::$frontId && (int) $page['is_published']) {
            header('Location: ' . url('/', $_GET), true, 301);
            exit;
        }
        $canEdit = Auth::atLeast(self::ROLE);
        // 非公開のページは管理者だけ（それ以外の人には 404）。公開中で表示するロールに足りない人には 403
        $need = (int) $page['is_published'] ? self::viewRole($page) : self::ROLE;
        if (!$canEdit && !$this->api->can($need)) {
            abort((int) $page['is_published'] ? 403 : 404);
        }
        $fileError = '';
        try {
            $content = $this->files->read((string) $page['slug']);
            if ($content === null) {
                $fileError = '本文のファイル（' . $this->files->displayPath((string) $page['slug']) . '）がありません。';
            }
        } catch (RuntimeException $e) {
            $content = null;
            $fileError = $e->getMessage();
        }
        if ($fileError !== '') {
            error_log('Plugin [' . $this->api->id . '] ' . $page['slug'] . ': ' . $fileError);
        }
        $this->api->view('page', [
            'page'      => $page,
            'html'      => (string) $content,   // パースもサニタイズもせず、ファイルの HTML をそのまま出す
            'canEdit'   => $canEdit,
            'isHome'    => $asFront,
            'fileError' => $canEdit ? $fileError : '',
        ], $asFront ? '' : $page['title']);
    }

    /* ---------------------------------------------------------------
     * 管理画面
     * --------------------------------------------------------------- */

    private function admin(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            match (input('action')) {
                'save'     => $this->save(),
                'settings' => $this->saveSettings(),
                'delete'   => $this->destroy(),
                'adopt'    => $this->adopt(),
                default    => abort(400),
            };
            return;
        }
        if (query('action') === 'new') {
            $this->form($this->blank());
        }
        if (query('id') !== '') {
            $page = $this->find((int) query('id'));
            [$page['content'], $error] = $this->readForForm((string) $page['slug']);
            $page['base_hash'] = $this->files->hash((string) $page['slug']);
            $this->form($page, $error !== '' ? [$error] : []);
        }
        $pages = db_all(
            "SELECT p.*, u.display_name AS author_name FROM {$this->table} p
               LEFT JOIN users u ON u.id = p.author_id ORDER BY p.sort_order, p.id"
        );
        foreach ($pages as &$p) {
            $p['file_mtime'] = $this->files->mtime((string) $p['slug']);
        }
        unset($p);
        $this->api->adminView('admin_list', [
            'pages'   => $pages,
            'orphans' => array_values(array_diff($this->files->slugs(), array_column($pages, 'slug'))),
        ], '固定ページ（ファイル）');
    }

    /** 編集フォーム用に本文を読む。[本文, エラー] */
    private function readForForm(string $slug): array
    {
        try {
            $s = $this->files->read($slug);
            return $s === null
                ? ['', '本文のファイル（' . $this->files->displayPath($slug) . '）がありません。保存すると作成します。']
                : [$s, ''];
        } catch (RuntimeException $e) {
            return ['', $e->getMessage() . ' 保存すると上書きします。'];
        }
    }

    private function blank(): array
    {
        $next = (int) db_val("SELECT COALESCE(MAX(sort_order), 0) + 10 FROM {$this->table}");
        return [
            'id' => null, 'title' => '', 'slug' => '', 'content' => '', 'sort_order' => $next, 'base_hash' => '',
            'is_published' => 1, 'show_in_nav' => 0, 'view_role' => 'public', 'created_at' => null, 'updated_at' => null,
        ];
    }

    private function find(int $id): array
    {
        return db_one("SELECT * FROM {$this->table} WHERE id = ?", [$id]) ?? abort(404);
    }

    private function save(): never
    {
        $id = (int) input('id');
        $current = $id > 0 ? $this->find($id) : null;
        $content = is_string($_POST['content'] ?? null) ? $_POST['content'] : '';
        $data = [
            'title'        => input('title'),
            'slug'         => strtolower(input('slug')),
            'content'      => rtrim(str_replace(["\r\n", "\r"], "\n", $content)),
            'sort_order'   => (int) input('sort_order'),
            'is_published' => checked('is_published') ? 1 : 0,
            'show_in_nav'  => checked('show_in_nav') ? 1 : 0,
            'view_role'    => input('view_role', 'public'),
        ];
        $baseHash = input('base_hash');

        $errors = [];
        if ($data['title'] === '') {
            $errors[] = 'タイトルを入力してください。';
        } elseif (mb_strlen($data['title']) > 200) {
            $errors[] = 'タイトルは 200 文字以内で入力してください。';
        }
        if ($data['slug'] === '') {
            $errors[] = 'スラッグを入力してください。';
        } elseif (!preg_match(self::SLUG_PATTERN, $data['slug'])) {
            $errors[] = 'スラッグは半角英小文字・数字・ハイフン（-）・アンダースコア（_）で 100 文字以内にしてください（先頭は英数字）。';
        } elseif (db_val("SELECT 1 FROM {$this->table} WHERE slug = ? AND id <> ?", [$data['slug'], $id])) {
            $errors[] = 'このスラッグはほかのページで使われています。';
        } elseif (self::$rootUrls && self::slugTaken($data['slug'])) {
            $errors[] = '「/' . $data['slug'] . '」は本体かほかのプラグインのページで使われているので、このスラッグは使えません（直下の URL にしないなら使えます）。';
        } elseif ($current === null && $this->files->exists($data['slug'])) {
            $errors[] = '「' . $this->files->displayPath($data['slug']) . '」がすでにあります。一覧の「登録されていないファイル」から登録するか、別のスラッグにしてください。';
        }
        if (strlen($data['content']) > PageFileStore::MAX_BYTES) {
            $errors[] = '本文が長すぎます。';
        }
        if ($data['sort_order'] < -100000 || $data['sort_order'] > 100000) {
            $errors[] = '表示順は -100000〜100000 の数値で入力してください。';
        }
        if (!isset(self::VIEW_ROLES[$data['view_role']])) {
            $errors[] = '表示するロールを選んでください。';
        }
        // 編集中にサーバー上でファイルが書き換えられていたら、上書きする前に知らせる（もう一度保存すると上書き）
        if (!$errors && $current !== null && ($fileHash = $this->files->hash((string) $current['slug'])) !== $baseHash) {
            $errors[] = '編集している間に、本文のファイル（' . $this->files->displayPath((string) $current['slug'])
                . '）がサーバー上で変更されました。このまま上書きしてよければ、もう一度保存してください。';
            $baseHash = $fileHash;
        }
        if ($errors) {
            $this->form(['id' => $current['id'] ?? null, 'created_at' => $current['created_at'] ?? null,
                'updated_at' => $current['updated_at'] ?? null, 'base_hash' => $baseHash] + $data, $errors);
        }

        $now = now();
        $db = db();
        $db->beginTransaction();
        $renamed = false;
        try {
            if ($current === null) {
                db_exec(
                    "INSERT INTO {$this->table} (title, slug, sort_order, is_published, show_in_nav, view_role, author_id, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [$data['title'], $data['slug'], $data['sort_order'], $data['is_published'],
                     $data['show_in_nav'], $data['view_role'], current_user()['id'] ?? null, $now, $now]
                );
                $id = (int) $db->lastInsertId();
                $msg = '固定ページを作成しました。';
            } else {
                db_exec(
                    "UPDATE {$this->table} SET title = ?, slug = ?, sort_order = ?, is_published = ?, show_in_nav = ?, view_role = ?, updated_at = ?
                      WHERE id = ?",
                    [$data['title'], $data['slug'], $data['sort_order'], $data['is_published'],
                     $data['show_in_nav'], $data['view_role'], $now, $id]
                );
                // スラッグを変えたら、ファイルの名前も変える（前の本文は _history/ に残る）
                $this->files->rename((string) $current['slug'], $data['slug']);
                $renamed = $current['slug'] !== $data['slug'];
                $msg = '固定ページを更新しました。';
            }
            $this->files->write($data['slug'], $data['content']);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            if ($renamed) {
                try {
                    $this->files->rename($data['slug'], (string) $current['slug']);   // ファイル名を元に戻す
                } catch (Throwable) {
                }
            }
            error_log('Plugin [' . $this->api->id . '] save failed: ' . $e);
            $this->form(['id' => $current['id'] ?? null, 'created_at' => $current['created_at'] ?? null,
                'updated_at' => $current['updated_at'] ?? null, 'base_hash' => $baseHash] + $data,
                ['保存できませんでした：' . $e->getMessage()]);
        }
        Backup::run();
        flash('success', $msg);
        redirect('/admin/plugin/' . $this->api->id, ['id' => $id]);
    }

    /** 一覧画面の設定（直下の URL） */
    private function saveSettings(): never
    {
        $this->api->saveSetting('root_urls', checked('root_urls') ? '1' : '0');
        flash('success', 'URL の設定を保存しました。');
        redirect('/admin/plugin/' . $this->api->id);
    }

    /** 削除：DB の行を消し、本文のファイルは _trash/ に移す */
    private function destroy(): never
    {
        $page = $this->find((int) input('id'));
        try {
            $this->files->trash((string) $page['slug']);
        } catch (RuntimeException $e) {
            flash('error', '本文のファイルを移せなかったので、削除しませんでした：' . $e->getMessage());
            redirect('/admin/plugin/' . $this->api->id);
        }
        db_exec("DELETE FROM {$this->table} WHERE id = ?", [$page['id']]);
        Backup::run();
        flash('success', '「' . $page['title'] . '」を削除しました（本文のファイルは ' . $this->files->displayPath() . '_trash/ に移しました）。');
        redirect('/admin/plugin/' . $this->api->id);
    }

    /** サーバー上に置かれた（DB に無い）{slug}.html を、非公開のページとして登録する */
    private function adopt(): never
    {
        $slug = input('slug');
        if (!preg_match(self::SLUG_PATTERN, $slug) || !$this->files->exists($slug)) {
            abort(400);
        }
        if (db_val("SELECT 1 FROM {$this->table} WHERE slug = ?", [$slug])) {
            flash('error', 'このスラッグのページはすでにあります。');
            redirect('/admin/plugin/' . $this->api->id);
        }
        $now = now();
        db_exec(
            "INSERT INTO {$this->table} (title, slug, sort_order, is_published, show_in_nav, view_role, author_id, created_at, updated_at)
             VALUES (?, ?, ?, 0, 0, 'public', ?, ?, ?)",
            [$slug, $slug, (int) db_val("SELECT COALESCE(MAX(sort_order), 0) + 10 FROM {$this->table}"),
             current_user()['id'] ?? null, $now, $now]
        );
        $id = (int) db()->lastInsertId();
        Backup::run();
        flash('success', '「' . $slug . '.html」を非公開のページとして登録しました。タイトルなどを入力して公開してください。');
        redirect('/admin/plugin/' . $this->api->id, ['id' => $id]);
    }

    private function form(array $page, array $errors = []): never
    {
        if ($errors && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            http_response_code(422);
        }
        $this->api->adminView('admin_form', [
            'page'   => $page,
            'errors' => $errors,
        ], $page['id'] ? '固定ページを編集' : '固定ページを追加');
    }
}
