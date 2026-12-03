<?php
/**
 * @var PluginApi $api
 * @var array $page
 * @var string $html  Html::render() 済み（サニタイズ済み）の本文
 * @var bool $canEdit
 * @var string $fileError  本文のファイルを読めなかったときの説明（編集者以上にだけ渡す）
 */
?>
<div class="layout">
  <div class="layout__main">
    <article class="entry entry--page">
      <?php // タイトルはメニューと <title> にだけ使い、ページ上には出さない（読み上げ用に見出しは残す） ?>
      <h1 class="visually-hidden"><?= e($page['title']) ?></h1>
      <?php if (!(int) $page['is_published'] || $canEdit || $fileError !== ''): ?>
        <header class="entry__header">
          <?php if (!(int) $page['is_published']): ?>
            <p class="alert alert--info">このページは非公開です（編集者以上の人だけに表示されています）。</p>
          <?php endif; ?>
          <?php if ($fileError !== ''): ?>
            <p class="alert alert--error"><?= e($fileError) ?></p>
          <?php endif; ?>
          <?php if ($canEdit): ?>
            <a class="btn btn--sm" href="<?= e($api->adminUrl('', ['id' => (int) $page['id']])) ?>">このページを編集</a>
          <?php endif; ?>
        </header>
      <?php endif; ?>

      <div class="entry-content">
        <?= $html ?>
      </div>
    </article>
  </div>
  <?= render('front/_sidebar') ?>
</div>
