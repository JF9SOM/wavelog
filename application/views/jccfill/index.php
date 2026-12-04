<?php $mic = 'https://www.tele.soumu.go.jp/musen/list?ST=1&amp;OF=2&amp;DA=0&amp;DC=3&amp;OW=AT'; ?>
<div class="container mt-3">
	<h2>JCC/JCG補完</h2>
	<p>日本局のQSOで空欄になっているJCC/JCG番号(county)とQTHを入力します。入力済みの欄は上書きしません。数分おきに自動で実行されます。</p>
	<ul>
		<li>QTHは、番号と一致する免許上の住所があればそれを、なければ番号が示す市区名(郡の番号は郡名まで)を入れます。</li>
		<li><code>/</code> 付きの局には番号を自動入力しません。番号が入力済みなら、QTHだけを番号から入れます。</li>
	</ul>

	<?php foreach (($this->session->flashdata('jccfill') ?: array()) as $flash) { ?>
		<div class="alert alert-<?php echo $flash[0]; ?> py-2"><?php echo html_escape($flash[1]); ?></div>
	<?php } ?>

	<p>取り込み済み <?php echo number_format($counts['calls']); ?> 局。<code>/</code> の付かない局の <?php echo number_format($counts['total']); ?> QSOのうち、番号が空欄 <?php echo number_format($counts['no_cnty']); ?> 件、QTHが空欄 <?php echo number_format($counts['no_qth']); ?> 件。</p>

	<div class="card mb-3">
		<div class="card-body">
			<ol>
				<li>下のリンクを開き、表示された内容をファイルに保存する(⌘S / Ctrl+S)。全国の一覧は、ファイル名の末尾にリンクの番号を付ける(例: <code>mic_list_02.json</code>)</li>
				<li>保存したファイルを選んで「取り込む」を押す(一度に<?php echo $max_files; ?>個まで)</li>
			</ol>
			<form method="post" action="<?php echo site_url('jccfill/upload'); ?>" enctype="multipart/form-data">
				<div class="input-group">
					<input type="file" class="form-control" name="lists[]" id="jccfillFiles" data-max="<?php echo $max_files; ?>" accept=".json,.txt,application/json" multiple required>
					<button type="submit" class="btn btn-primary">取り込む</button>
				</div>
			</form>
			<small class="text-muted">総務省の利用規約は短時間の大量アクセスを禁じています。間を空けて保存してください。</small>
		</div>
	</div>

	<h4>全国の一覧(1ファイル1万件)</h4>
	<?php
		// While a refresh is under way the buttons show how far it has come
		$refreshing = !empty($staged['starts']);
		$shown = $refreshing ? $staged : $pages;
	?>
	<?php if ($shown['total'] === 0) { ?>
		<p><a href="<?php echo $mic; ?>&amp;SC=1" target="_blank" rel="noopener noreferrer">1ページ目を開く</a><br>
		<small class="text-muted">これを取り込むと総件数が分かり、残りのリンクが並びます。</small></p>
	<?php } else { ?>
		<?php if ($refreshing) { ?>
			<div class="alert alert-info py-2 d-flex justify-content-between align-items-center">
				<span>取り直し中: <?php echo count($staged['starts']); ?> / <?php echo (int) ceil($staged['total'] / Jccfill_model::PAGE_SIZE); ?> ページ(更新日 <?php echo $staged['oldest']; ?><?php if ($staged['oldest'] !== $staged['newest']) echo ' 〜 ' . $staged['newest']; ?>)。すべてそろうと自動で入れ替わります。それまでは今の一覧<?php if ($pages['complete']) echo '(更新日 ' . $pages['newest'] . ')'; ?>を使います。</span>
				<form method="post" action="<?php echo site_url('jccfill/cancel_refresh'); ?>" onsubmit="return confirm('取り直し中のページをすべて削除します。');">
					<button type="submit" class="btn btn-sm btn-outline-danger text-nowrap">取り直しを中止</button>
				</form>
			</div>
		<?php } ?>
		<p>総件数 <?php echo number_format($shown['total']); ?> 件。
			<?php if (!$refreshing && $pages['complete']) { ?>
				<span class="badge bg-success">すべて取り込み済み</span>
				<?php if ($pages['oldest'] !== $pages['newest']) { ?><small class="text-muted">更新日が <?php echo $pages['oldest']; ?> から <?php echo $pages['newest']; ?> まで混在しています。</small><?php } ?>
				<br><small class="text-muted">更新するときは、同じリンクから保存し直して取り込みます。数日に分けてもかまいません。</small>
			<?php } elseif (!$refreshing) { ?>
				<span class="badge bg-warning text-dark">全部そろうまで、分割一覧は使われません</span>
			<?php } ?>
		</p>
		<div class="d-flex flex-wrap gap-2 mb-3">
			<?php for ($start = 1; $start <= $shown['total']; $start += Jccfill_model::PAGE_SIZE) { $b = $shown['starts'][$start] ?? null; ?>
				<a class="btn btn-sm <?php echo $b ? 'btn-success' : 'btn-outline-primary'; ?>" target="_blank" rel="noopener noreferrer"
					href="<?php echo $mic; ?>&amp;SC=<?php echo $start; ?>" title="<?php echo $b ? '取り込み済み ' . $b->last_update : '未取り込み'; ?>"><?php $page = (int) (($start - 1) / Jccfill_model::PAGE_SIZE) + 1; echo sprintf('%02d', $page) . ' (' . number_format($start) . '〜)'; ?></a>
			<?php } ?>
		</div>
	<?php } ?>

	<h4>コールサインの先頭で絞った一覧</h4>
	<div class="input-group mb-1" style="max-width: 22rem;">
		<input type="text" class="form-control" id="jccfillPrefix" maxlength="12" placeholder="例: JH9">
		<button type="button" class="btn btn-outline-primary" id="jccfillOpen" data-url="https://www.tele.soumu.go.jp/musen/list?ST=1&amp;OF=2&amp;DA=0&amp;DC=3&amp;OW=AT&amp;SC=1&amp;MA=">開く</button>
	</div>
	<p><small class="text-muted">結果が1万件以内に収まるように指定してください。このファイルは単独で使われます。</small></p>

	<?php if (!empty($batches)) { ?>
		<h4>取り込んだファイル</h4>
		<table class="table table-sm table-striped align-middle">
			<thead><tr><th>内容</th><th>件数</th><th>総務省の更新日</th><th></th></tr></thead>
			<tbody>
			<?php foreach ($batches as $b) { ?>
				<tr>
					<td><?php echo $b->paged ? ($b->paged == Jccfill_model::STAGED ? '(取り直し中) ' : '') . '全国 ' . sprintf('%02d', (int) (($b->start_no - 1) / Jccfill_model::PAGE_SIZE) + 1) . ' (' . number_format($b->start_no) . '件目〜)' : html_escape(substr($b->batch, 5)); ?></td>
					<td><?php echo number_format($b->records); ?></td>
					<td><?php echo html_escape($b->last_update); ?></td>
					<td class="text-end">
						<form method="post" action="<?php echo site_url('jccfill/delete'); ?>">
							<input type="hidden" name="batch" value="<?php echo html_escape($b->batch); ?>">
							<button type="submit" class="btn btn-sm btn-outline-danger">削除</button>
						</form>
					</td>
				</tr>
			<?php } ?>
			</tbody>
		</table>
	<?php } ?>

	<p class="small text-muted">総務省の一覧から入れる番号とQTHは免許上の現在の所在地に基づきます。移転や移動運用は反映されません。</p>
	<p class="small text-muted">このサービスは、総務省 電波利用ポータルのWeb-API 機能を利用して取得した情報をもとに作成しているが、サービスの内容は総務省によって保証されたものではない。</p>
</div>
