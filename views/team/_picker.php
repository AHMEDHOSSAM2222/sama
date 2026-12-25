<?php if ($scope['split']): /* one of their teams, or everyone together */ ?>
<select name="team_id" data-autosubmit aria-label="<?= e(__('Team')) ?>">
  <option value="all"<?= selected($team, 'all') ?>><?= e(__('All my teams')) ?></option>
  <?= team_options(array_values($scope['options']), $team) ?>
  <?php if ($scope['others']): ?><option value="others"<?= selected($team, 'others') ?>><?= e(__('Others you are responsible for')) ?></option><?php endif; ?>
</select>
<?php elseif ($team !== null): ?><input type="hidden" name="team_id" value="<?= e((string) $team) ?>"><?php endif; ?>
