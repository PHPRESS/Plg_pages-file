<?php
/**
 * エディター部分（data-editor・data-post-form）は本体の記事の編集画面と同じ作りなので、
 * 本体の admin.js がそのまま動く（メディアの挿入・ギャラリー・プレビュー・未保存の警告・Ctrl+S）。
 *
 * @var PluginApi $api
 * @var array $page
 * @var array $errors
 */
$isNew = empty($page['id']);
?>
<div class="adm-head">
  <h1 class="adm-head__title"><?= $isNew ? '固定ページを追加' : '固定ページを編集' ?></h1>
  <div class="adm-head__actions">
    <?php if (!$isNew): ?>
      <a class="btn" href="<?= e($api->url(PagesFilePlugin::pathOf($page))) ?>" target="_blank" rel="noopener">ページを表示 ↗</a>
      <a class="btn" href="<?= e($api->adminUrl('', ['action' => 'new'])) ?>">＋ 新規追加</a>
    <?php endif; ?>
    <a class="btn" href="<?= e($api->adminUrl()) ?>">一覧へ</a>
  </div>
</div>

<?php if ($errors): ?>
  <div class="alert alert--error" role="alert">
    <ul class="alert__list"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul>
  </div>
<?php endif; ?>

<form class="post-form" method="post" action="<?= e($api->adminUrl()) ?>" data-post-form>
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">
  <input type="hidden" name="id" value="<?= $isNew ? '' : (int) $page['id'] ?>">
  <input type="hidden" name="base_hash" value="<?= e((string) ($page['base_hash'] ?? '')) ?>">
  <div class="post-form__main">
    <div class="form-row">
      <label class="visually-hidden" for="title">タイトル</label>
      <input class="form-control form-control--title" type="text" id="title" name="title" maxlength="200" required
             placeholder="タイトルを入力" value="<?= e($page['title']) ?>">
    </div>

    <div class="editor" data-editor>
      <div class="editor__bar">
        <div class="editor__media">
          <button type="button" class="btn btn--sm" data-media-open="insert">
            <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path fill="currentColor" d="M4 5h16a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Zm1 2v8.6l4-4 3 3 2-2 5 5V7H5Zm10.5 1a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3Z"/></svg>
            メディアを追加
          </button>
          <button type="button" class="btn btn--sm" data-media-open="gallery">
            <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path fill="currentColor" d="M3 3h8v8H3V3Zm2 2v4h4V5H5Zm8-2h8v8h-8V3Zm2 2v4h4V5h-4ZM3 13h8v8H3v-8Zm2 2v4h4v-4H5Zm8-2h8v8h-8v-8Zm2 2v4h4v-4h-4Z"/></svg>
            ギャラリー
          </button>
        </div>
        <div class="editor__tabs" role="tablist">
          <button type="button" class="editor__tab is-active" role="tab" aria-selected="true" data-editor-tab="code">コード</button>
          <button type="button" class="editor__tab" role="tab" aria-selected="false" data-editor-tab="preview">プレビュー</button>
        </div>
      </div>
      <div class="qt-toolbar" data-quicktags aria-label="タグの挿入"></div>
      <label class="visually-hidden" for="content">本文</label>
      <textarea class="editor__textarea" id="content" name="content" rows="22" spellcheck="false"
                placeholder="本文を入力（HTML タグが使えます。空行で段落、改行はそのまま改行になります）"><?= e($page['content']) ?></textarea>
      <div class="editor__preview entry-content" data-editor-preview hidden></div>
    </div>
    <p class="form-help">
      <?php $validSlug = preg_match(PagesFilePlugin::SLUG_PATTERN, (string) $page['slug']) === 1; ?>
      本文は <code><?= e($validSlug ? PagesFilePlugin::files()->displayPath((string) $page['slug']) : PagesFilePlugin::files()->displayPath() . '{スラッグ}.html') ?></code> に保存します（サーバー上で直接編集もできます）。
      本文の書き方は記事と同じです。空行で段落が分かれ、改行はそのまま改行になります。YouTube の URL を 1 行だけで書くと動画が埋め込まれます。
    </p>
  </div>

  <aside class="post-form__side">
    <section class="panel">
      <h2 class="panel__title">公開</h2>
      <?php if (!$isNew): ?>
        <p class="muted small">
          作成日時: <?= e(fmt_date($page['created_at'] ?? null, 'Y.m.d H:i')) ?><br>
          最終更新: <?= e(fmt_date($page['updated_at'] ?? null, 'Y.m.d H:i')) ?>
          <?php if (preg_match(PagesFilePlugin::SLUG_PATTERN, (string) $page['slug']) && ($mt = PagesFilePlugin::files()->mtime((string) $page['slug'])) !== null): ?>
            <br>ファイルの更新: <?= e(date('Y.m.d H:i', $mt)) ?>
          <?php endif; ?>
        </p>
      <?php endif; ?>
      <label class="check"><input type="checkbox" name="is_published" value="1"<?= (int) $page['is_published'] ? ' checked' : '' ?>> 公開する</label>
      <p class="form-help">非公開のページは、編集者以上の人だけが表示できます（下書きに使えます）。</p>
      <div class="form-row">
        <label class="form-label" for="view_role">表示するロール</label>
        <select class="form-control" id="view_role" name="view_role">
          <?php foreach (PagesFilePlugin::VIEW_ROLES as $value => $label): ?>
            <option value="<?= e($value) ?>"<?= PagesFilePlugin::viewRole($page) === $value ? ' selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
        <p class="form-help">公開中のページを見られる人です。見られない人には、メニューやサイドバーのリンクも出ません。
          <?php if (App::isPrivate()): ?>会員限定サイトなので、「全員」でもログインした人だけが見られます。<?php endif; ?></p>
      </div>
      <div class="panel__actions">
        <button class="btn btn--primary btn--block" type="submit"><?= $isNew ? '保存する' : '更新する' ?></button>
        <?php if (!$isNew): ?>
          <button class="btn btn--danger btn--block" type="submit" form="delete-page-form">このページを削除</button>
        <?php endif; ?>
      </div>
    </section>

    <section class="panel">
      <h2 class="panel__title"><label for="slug">スラッグ（URL）</label></h2>
      <input class="form-control" type="text" id="slug" name="slug" maxlength="100" required
             pattern="[a-z0-9][a-z0-9_\-]*" placeholder="例: about" value="<?= e($page['slug']) ?>">
      <p class="form-help">半角英小文字・数字・<code>-</code>・<code>_</code>。ページは <code><?= e($api->url(PagesFilePlugin::rootUrls() ? '/' : PagesFilePlugin::PREFIX)) ?>{スラッグ}</code> で表示されます。</p>
    </section>

    <section class="panel">
      <h2 class="panel__title"><label for="sort_order">表示順</label></h2>
      <input class="form-control" type="number" id="sort_order" name="sort_order" min="-100000" max="100000" step="1"
             value="<?= (int) $page['sort_order'] ?>">
      <p class="form-help">小さい順にメニューとサイドバーに並びます。</p>
      <label class="check"><input type="checkbox" name="show_in_nav" value="1"<?= (int) $page['show_in_nav'] ? ' checked' : '' ?>> ヘッダーのメニューに表示</label>
    </section>
  </aside>
</form>

<?php if (!$isNew): ?>
  <form id="delete-page-form" method="post" action="<?= e($api->adminUrl()) ?>"
        data-confirm="このページを削除します。元に戻せません。よろしいですか？">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="delete">
    <input type="hidden" name="id" value="<?= (int) $page['id'] ?>">
  </form>
<?php endif; ?>
