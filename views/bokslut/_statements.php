<?php
// K2 resultaträkning or balansräkning. Needs: $ar, $which ('income'|'balance'), $curLabel. Whole kronor.
$kr = fn (int $ore) => number_format((int) round($ore / 100), 0, ',', "\u{00A0}");
$prevRows = $ar['prev'] ? $ar['prev'][$which] : null;
$rows = $ar['cur'][$which];
?>
<table class="ar-table">
  <thead><tr><th><?= e(t('k2.amounts_in_sek')) ?></th><th class="right"><?= e($curLabel) ?></th><?php if ($prevRows): ?><th class="right"><?= e($ar['prevLabel']) ?></th><?php endif; ?></tr></thead>
  <tbody>
  <?php foreach ($rows as $i => $row):
      $p = $prevRows[$i]['amount'] ?? 0;
      if ($row['type'] === 'line' && $row['amount'] === 0 && $p === 0) { continue; }
      if ($row['type'] === 'sum') {
          // Skip a sum whose lines are all empty
          $any = false;
          for ($j = $i - 1; $j >= 0 && $rows[$j]['type'] === 'line'; $j--) { $any = $any || $rows[$j]['amount'] !== 0 || ($prevRows[$j]['amount'] ?? 0) !== 0; }
          if (!$any) { continue; }
      }
      if ($row['type'] === 'head') {
          $any = false;
          for ($j = $i + 1; isset($rows[$j]) && $rows[$j]['type'] === 'line'; $j++) { $any = $any || $rows[$j]['amount'] !== 0 || ($prevRows[$j]['amount'] ?? 0) !== 0; }
          if (!$any) { continue; }
      }
  ?>
    <tr class="ar-<?= e($row['type']) ?>">
      <td><?= e(t($row['key'])) ?></td>
      <?php if (in_array($row['type'], ['head', 'side'], true)): ?><td></td><?php if ($prevRows): ?><td></td><?php endif; ?>
      <?php else: ?><td class="right mono"><?= e($kr($row['amount'])) ?></td><?php if ($prevRows): ?><td class="right mono muted"><?= e($kr($p)) ?></td><?php endif; ?><?php endif; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
