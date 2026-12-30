<p class="hint" style="margin-top:0"><?= e(__('Open a report, choose the period and the people, then download it as Excel or PDF with the company\'s logo.')) ?></p>
<div class="report-topics">
<?php foreach ($topics as $topic): ?>
  <section class="card">
    <div class="card-header"><h2><?= icon($topic['icon']) ?> <?= e($topic['label']) ?></h2></div>
    <ul class="report-list">
    <?php foreach ($topic['reports'] as $key => $r): ?>
      <li><a href="<?= e(url('/reports/' . $key)) ?>"><b><?= e($r['title']) ?></b><small><?= e($r['about']) ?></small></a></li>
    <?php endforeach; ?>
    </ul>
  </section>
<?php endforeach; ?>
</div>
