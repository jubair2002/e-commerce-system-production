<?php foreach (get_flashes() as $f): ?>
	<div class="alert alert-<?= htmlspecialchars($f['type'], ENT_QUOTES, 'UTF-8') ?> alert-dismissible fade show p-lr-20 p-tb-12 m-b-20" role="alert" style="border-radius: 10px;">
		<?= htmlspecialchars($f['message'], ENT_QUOTES, 'UTF-8') ?>
		<button type="button" class="close" data-dismiss="alert" aria-label="Close">
			<span aria-hidden="true">&times;</span>
		</button>
	</div>
<?php endforeach; ?>
