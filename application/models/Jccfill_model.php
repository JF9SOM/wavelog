<?php

defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Fork-only: fills empty COL_CNTY / COL_STATE / COL_QTH of Japanese (DXCC 339) QSOs.
 *
 * Numbers come from earlier QSOs with the same call, or from list files of the
 * MIC (Soumu) radio station search which the operator downloaded and uploaded.
 *
 * Only empty fields are written, and upload status columns are left alone
 * on purpose so that nothing is re-uploaded. Every change goes to jcc_fill_log.
 * Portable calls (with a slash) never get a number or a licensed address:
 * neither an earlier QSO nor the licence database says where they were
 * operating. Their QTH is only filled from a number already entered.
 */
class Jccfill_model extends CI_Model {

	/* Largest number of records one list request returns (DC=3) */
	const PAGE_SIZE = 10000;

	/* A split list must be the nationwide one, which is far longer than this */
	const NATIONWIDE_MIN = 100000;

	/* Values of jcc_mic_batch.paged: the nationwide list in use, and its successor being collected */
	const ACTIVE = 1;
	const STAGED = 2;

	private function japanese_qsos($where, $portable = false) {
		return $this->db->query("SELECT q.COL_PRIMARY_KEY id, UPPER(q.COL_CALL) callsign, q.COL_CNTY cnty, s.user_id
			FROM " . $this->config->item('table_name') . " q
			JOIN station_profile s ON s.station_id = q.station_id
			WHERE q.COL_DXCC = 339" . ($portable ? "" : " AND q.COL_CALL NOT LIKE '%/%'") . " AND " . $where)->result();
	}

	/** @return array ['cnty' => QSOs given a number, 'qth' => QSOs given a QTH] */
	public function autofill() {
		$done = array('cnty' => 0, 'qth' => 0);

		$pending = $this->japanese_qsos("IFNULL(q.COL_CNTY, '') = ''");
		$known = $this->known_numbers(array_column($pending, 'callsign'));
		$directory = $this->lookup(array_column($pending, 'callsign'));
		foreach ($pending as $qso) {
			$numbers = $known[$qso->user_id][$qso->callsign] ?? array();
			$entry = $directory[$qso->callsign] ?? null;
			if (!empty($numbers)) {
				// Earlier QSOs which disagree mean the station moved: leave it alone
				$cnty = $this->single_number($numbers);
				if ($cnty === '') {
					continue;
				}
				$qth = ($entry !== null && $this->compatible($cnty, $entry['cnty'])) ? $entry['qth'] : '';
				$this->add($done, $this->fill_qso($qso->id, substr($cnty, 0, 2), $cnty, $qth, 'history'));
			} elseif ($entry !== null) {
				$this->add($done, $this->fill_qso($qso->id, $entry['state'], $entry['cnty'], $entry['qth'], 'mic'));
			}
		}

		// QSOs which have a number already but no QTH, portable calls included
		$this->load->library('jacounty');
		$pending = $this->japanese_qsos("IFNULL(q.COL_CNTY, '') <> '' AND IFNULL(q.COL_QTH, '') = ''", true);
		$listed = $this->listed(array_column($pending, 'callsign'));
		foreach ($pending as $qso) {
			$cnty = trim($qso->cnty);
			// A portable call was not at its licensed address
			$rows = strpos($qso->callsign, '/') === false ? ($listed[$qso->callsign] ?? array()) : array();
			$qth = $this->listed_address($cnty, $rows);
			$source = 'mic';
			if ($qth === '') {
				$qth = $this->jacounty->name_of($cnty);
				$source = 'number';
			}
			if ($qth !== '') {
				$this->add($done, $this->fill_qso($qso->id, substr($cnty, 0, 2), '', $qth, $source));
			}
		}
		return $done;
	}

	/* The one licensed address of a call which lies at the logged number, or '' */
	private function listed_address($cnty, $rows) {
		$exact = $wards = array();
		foreach ($rows as $row) {
			if ($row->cnty === $cnty) {
				$exact[$row->location] = true;
			} elseif ($this->compatible($cnty, $row->cnty)) {
				$wards[$row->location] = true;
			}
		}
		$places = empty($exact) ? $wards : $exact;
		return count($places) === 1 ? (string) array_key_first($places) : '';
	}

	private function add(&$done, $result) {
		$done['cnty'] += $result['cnty'];
		$done['qth'] += $result['qth'];
	}

	/* The same place, where a city number also covers its own wards */
	private function compatible($logged, $listed) {
		return $logged === $listed || (strlen($logged) === 4 && strlen($listed) === 6 && strpos($listed, $logged) === 0);
	}

	private function known_numbers($calls) {
		$known = array();
		foreach (array_chunk(array_values(array_unique($calls)), 500) as $chunk) {
			$sql = "SELECT DISTINCT s.user_id, UPPER(q.COL_CALL) callsign, q.COL_CNTY cnty FROM " . $this->config->item('table_name') . " q
				JOIN station_profile s ON s.station_id = q.station_id
				WHERE q.COL_DXCC = 339 AND IFNULL(q.COL_CNTY, '') <> ''
				AND q.COL_CALL IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")";
			foreach ($this->db->query($sql, $chunk)->result() as $row) {
				$known[$row->user_id][$row->callsign][] = trim($row->cnty);
			}
		}
		return $known;
	}

	private function single_number($values) {
		$values = array_values(array_unique($values));
		sort($values, SORT_STRING);
		// A designated city together with one of its own wards: the ward is the more precise one
		if (count($values) === 2 && strlen($values[0]) === 4 && strlen($values[1]) === 6 && strpos($values[1], $values[0]) === 0) {
			$values = array($values[1]);
		}
		if (count($values) !== 1 || !preg_match('/^\d{4,6}$/', $values[0])) {
			return '';
		}
		return $values[0];
	}

	/**
	 * Writes whichever of county and QTH is still empty. Pass '' to leave one out.
	 *
	 * @return array ['cnty' => 0|1, 'qth' => 0|1]
	 */
	private function fill_qso($id, $state, $cnty, $qth, $source) {
		$table = $this->config->item('table_name');
		$none = array('cnty' => 0, 'qth' => 0);
		$this->db->trans_start();
		$old = $this->db->query("SELECT COL_STATE state, COL_CNTY cnty, COL_QTH qth FROM " . $table . " WHERE COL_PRIMARY_KEY = ? FOR UPDATE", array($id))->row();
		$result = $none;
		$old_state = trim($old->state ?? '');
		// Never overwrite anything, and never contradict a prefecture already entered
		if ($old !== null && ($old_state === '' || str_pad($old_state, 2, '0', STR_PAD_LEFT) === $state)) {
			$set = array();
			if ($cnty !== '' && trim($old->cnty ?? '') === '') {
				$set['COL_CNTY'] = $cnty;
				$result['cnty'] = 1;
				if ($old_state === '') {
					$set['COL_STATE'] = $state;
				}
			}
			if ($qth !== '' && trim($old->qth ?? '') === '') {
				$set['COL_QTH'] = $qth;
				$result['qth'] = 1;
			}
			if (!empty($set)) {
				$this->db->where('COL_PRIMARY_KEY', $id)->update($table, $set);
				$this->db->insert('jcc_fill_log', array(
					'qso_id' => $id, 'source' => $source,
					'old_state' => $old->state, 'old_cnty' => $old->cnty, 'old_qth' => $old->qth,
					'new_state' => $set['COL_STATE'] ?? $old->state,
					'new_cnty' => $set['COL_CNTY'] ?? (string) $old->cnty,
					'new_qth' => $set['COL_QTH'] ?? $old->qth,
					'created' => gmdate('Y-m-d H:i:s'),
				));
			}
		}
		$this->db->trans_complete();
		return $this->db->trans_status() ? $result : $none;
	}

	/**
	 * Calls whose listed locations point at exactly one number.
	 *
	 * @return array callsign => ['state', 'cnty', 'qth' ('' if there are several places)]
	 */
	public function lookup($calls) {
		$result = array();
		foreach ($this->listed($calls) as $callsign => $rows) {
			$codes = $states = $places = array();
			foreach ($rows as $row) {
				$codes[$row->cnty] = true;
				$states[$row->state] = true;
				$places[$row->location] = true;
			}
			if (count($codes) !== 1 || count($states) !== 1 || (string) array_key_first($codes) === '') {
				continue;
			}
			$result[$callsign] = array(
				'state' => str_pad((string) array_key_first($states), 2, '0', STR_PAD_LEFT),
				'cnty' => str_pad((string) array_key_first($codes), 4, '0', STR_PAD_LEFT),
				'qth' => count($places) === 1 ? (string) array_key_first($places) : '',
			);
		}
		return $result;
	}

	/* Every location the newest list knowing a call gives for it: callsign => rows */
	private function listed($calls) {
		$batches = array();
		foreach ($this->batches() as $b) {
			$batches[$b->batch] = $b;
		}
		$pages = $this->page_status();

		$found = array();
		foreach (array_chunk(array_values(array_unique($calls)), 500) as $chunk) {
			foreach ($this->db->where_in('callsign', $chunk)->get('jcc_mic')->result() as $row) {
				$b = $batches[$row->batch] ?? null;
				if ($b === null) {
					continue;
				}
				if ($b->paged == self::STAGED) {
					continue;
				}
				// A call may be split over two pages, so pages count only as a complete set
				if ($b->paged) {
					if (!$pages['complete']) {
						continue;
					}
					$found[$row->callsign][$pages['oldest']]['pages|' . $row->location . '|' . $row->batch] = $row;
				} else {
					$found[$row->callsign][$b->last_update][$row->batch . '|' . $row->location] = $row;
				}
			}
		}

		$result = array();
		foreach ($found as $callsign => $by_date) {
			// The newest list which knows the call wins
			krsort($by_date, SORT_STRING);
			$result[$callsign] = array_values(reset($by_date));
		}
		return $result;
	}

	public function batches() {
		return $this->db->order_by('paged DESC, start_no ASC, batch ASC')->get('jcc_mic_batch')->result();
	}

	/**
	 * State of the nationwide list, which arrives as several pages.
	 * $set is ACTIVE or STAGED.
	 *
	 * @return array ['total', 'starts' => start => batch row, 'complete', 'oldest', 'newest']
	 */
	public function page_status($set = self::ACTIVE) {
		$starts = array();
		$newest = null;
		foreach ($this->db->where('paged', $set)->get('jcc_mic_batch')->result() as $b) {
			$starts[(int) $b->start_no] = $b;
			if ($newest === null || array($b->last_update, $b->imported) > array($newest->last_update, $newest->imported)) {
				$newest = $b;
			}
		}
		$total = $newest === null ? 0 : (int) $newest->total;
		$complete = $total > 0;
		$dates = array();
		for ($start = 1; $start <= $total; $start += self::PAGE_SIZE) {
			if (isset($starts[$start])) {
				$dates[] = $starts[$start]->last_update;
			} else {
				$complete = false;
			}
		}
		$any = array_map(function ($b) { return $b->last_update; }, $starts);
		return array('total' => $total, 'starts' => $starts, 'complete' => $complete, 'oldest_any' => empty($any) ? '' : min($any),
			'oldest' => empty($dates) ? '' : min($dates), 'newest' => empty($dates) ? '' : max($dates));
	}

	/**
	 * Stores one list file, replacing an earlier upload of the same list.
	 *
	 * The record numbers inside a file restart at 1 on every page, so the page
	 * number of a split list has to come from the end of the file name.
	 *
	 * @return array [success, message]
	 */
	public function import($text, $filename) {
		$begin = strpos($text, '{');
		$end = strrpos($text, '}');
		$data = ($begin === false || $end === false) ? null : json_decode(substr($text, $begin, $end - $begin + 1), true);
		if (!isset($data['musenInformation']['totalCount']) || empty($data['musen'])) {
			return array(false, '総務省の一覧(JSON)として読めないか、中身が0件です。');
		}
		$total = (int) $data['musenInformation']['totalCount'];
		$last_update = (string) ($data['musenInformation']['lastUpdateDate'] ?? '');
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $last_update)) {
			return array(false, '一覧の更新日が読めません。');
		}

		$this->load->library('jacounty');
		$resolved = array();
		$rows = array();
		foreach ($data['musen'] as $station) {
			$info = $station['listInfo'] ?? array();
			if (strpos($info['radioStationPurpose'] ?? '', 'アマチュア') === false
				|| !preg_match('/（([0-9A-Z]{3,12})）\s*$/u', $info['name'] ?? '', $m)) {
				continue;
			}
			$location = mb_substr(trim($info['tdfkCd'] ?? ''), 0, 100);
			if (!array_key_exists($location, $resolved)) {
				$resolved[$location] = $this->jacounty->resolve_location($location);
			}
			$rows[$m[1] . '|' . $location] = array(
				'callsign' => $m[1], 'location' => $location,
				'state' => $resolved[$location]['state'] ?? '', 'cnty' => $resolved[$location]['cnty'] ?? '',
			);
		}
		if (empty($rows)) {
			return array(false, 'アマチュア局が含まれていません。');
		}

		$count = count($data['musen']);
		if ($count === $total) {
			// The whole result in one file, named after what its calls have in common
			$calls = array_values(array_column($rows, 'callsign'));
			$prefix = $calls[0];
			foreach ($calls as $call) {
				while ($prefix !== '' && strpos($call, $prefix) !== 0) {
					$prefix = substr($prefix, 0, -1);
				}
			}
			$batch = 'list:' . $prefix;
			$paged = 0;
			$label = ($prefix === '' ? '一覧' : $prefix) . ' の一覧';
		} else {
			if ($total < self::NATIONWIDE_MIN) {
				return array(false, '一覧の一部だけが入ったファイルです(' . $total . ' 件中 ' . $count . ' 件)。絞り込みは1万件以内にし、画面のリンク(DC=3)から保存してください。');
			}
			if (!preg_match('/[-_]0*([1-9]\d{0,2})\.[A-Za-z]+$/', $filename, $m)) {
				return array(false, '全国の一覧は、ファイル名の末尾にページ番号を付けてください(例: mic_list_02.json)。');
			}
			$page = (int) $m[1];
			$first = ($page - 1) * self::PAGE_SIZE + 1;
			if ($first > $total || $count !== min(self::PAGE_SIZE, $total - $first + 1)) {
				return array(false, 'ファイル名の番号 ' . $page . ' と中身の件数(' . $count . ' 件)が合いません。');
			}
			$active = $this->page_status(self::ACTIVE);
			$staged = $this->page_status(self::STAGED);
			// Newer pages are collected on the side while the complete list stays in use
			if (!empty($staged['starts']) && $last_update >= $staged['oldest_any']) {
				$paged = self::STAGED;
			} elseif ($active['complete'] && $last_update > $active['newest']) {
				$paged = self::STAGED;
			} elseif ($active['complete'] && $last_update < $active['oldest']) {
				return array(false, '使用中の一覧(更新日 ' . $active['oldest'] . ')より古いファイルです(' . $last_update . ')。');
			} else {
				$paged = self::ACTIVE;
			}
			$batch = ($paged === self::STAGED ? 'next:' : 'page:') . $first;
			$label = ($paged === self::STAGED ? '取り直し中の一覧 ' : '全国の一覧 ') . $page . ' ページ目';
			$problem = $this->wrong_page($batch, $last_update, $rows);
			if ($problem !== '') {
				return array(false, $label . ': ' . $problem);
			}
		}

		$this->db->trans_start();
		$this->db->delete('jcc_mic', array('batch' => $batch));
		foreach (array_chunk(array_values($rows), 1000) as $chunk) {
			foreach ($chunk as &$row) {
				$row['batch'] = $batch;
			}
			unset($row);
			$this->db->insert_batch('jcc_mic', $chunk);
		}
		$this->db->replace('jcc_mic_batch', array(
			'batch' => $batch, 'paged' => $paged, 'start_no' => $paged ? $first : 0, 'total' => $total,
			'records' => $count, 'last_update' => $last_update, 'imported' => gmdate('Y-m-d H:i:s'),
		));
		if ($paged) {
			// The list got shorter since an earlier download: drop pages past its end
			foreach ($this->db->where('paged', $paged)->where('start_no >', $total)->get('jcc_mic_batch')->result() as $b) {
				$this->delete_batch($b->batch);
			}
		}
		$note = '';
		if ($paged === self::STAGED) {
			$staged = $this->page_status(self::STAGED);
			if ($staged['complete']) {
				$this->switch_to_staged($staged['oldest']);
				$note = '。全ページがそろったので、新しい一覧に入れ替えました';
			} else {
				$note = '。新しい一覧は ' . count($staged['starts']) . ' / ' . (int) ceil($staged['total'] / self::PAGE_SIZE) . ' ページです。そろうまで今の一覧を使います';
			}
		}
		$this->db->trans_complete();
		if (!$this->db->trans_status()) {
			return array(false, $label . ': 保存に失敗しました。');
		}
		$unknown = count(array_filter($resolved, function ($r) { return empty($r['cnty']); }));
		return array(true, $label . ': ' . $count . ' 件を取り込みました(総務省の更新日 ' . $last_update . ')'
			. ($unknown > 0 ? '。番号を特定できない所在地が ' . $unknown . ' 種類あります' : '') . $note . '。');
	}

	private function switch_to_staged($since) {
		foreach ($this->db->where('paged', self::ACTIVE)->get('jcc_mic_batch')->result() as $b) {
			$this->delete_batch($b->batch);
		}
		// Older partial lists would bring back stations which have closed since
		foreach ($this->db->where('paged', 0)->where('last_update <', $since)->get('jcc_mic_batch')->result() as $b) {
			$this->delete_batch($b->batch);
		}
		$this->db->query("UPDATE jcc_mic SET batch = CONCAT('page:', SUBSTRING(batch, 6)) WHERE batch LIKE 'next:%'");
		$this->db->query("UPDATE jcc_mic_batch SET batch = CONCAT('page:', SUBSTRING(batch, 6)), paged = " . self::ACTIVE . " WHERE paged = " . self::STAGED);
	}

	/* Abandons a refresh which was started */
	public function delete_staged() {
		$this->db->trans_start();
		foreach ($this->db->where('paged', self::STAGED)->get('jcc_mic_batch')->result() as $b) {
			$this->delete_batch($b->batch);
		}
		$this->db->trans_complete();
	}

	/*
	 * Catches a file saved from one link but numbered as another. Only pages of
	 * the same update date can be compared: later updates shift the records.
	 */
	private function wrong_page($batch, $last_update, $rows) {
		$prefix = substr($batch, 0, 5);
		$dates = array();
		foreach ($this->db->like('batch', $prefix, 'after')->get('jcc_mic_batch')->result() as $b) {
			$dates[$b->batch] = $b->last_update;
		}
		$same = array();
		foreach (array_chunk(array_values(array_unique(array_column($rows, 'callsign'))), 1000) as $chunk) {
			foreach ($this->db->like('batch', $prefix, 'after')->where_in('callsign', $chunk)->get('jcc_mic')->result() as $row) {
				if (isset($rows[$row->callsign . '|' . $row->location])) {
					$same[$row->batch] = ($same[$row->batch] ?? 0) + 1;
				}
			}
		}
		foreach ($same as $other => $n) {
			if ($other !== $batch && $dates[$other] === $last_update && $n > count($rows) / 2) {
				return '同じ内容が ' . ((int) ((substr($other, 5) - 1) / self::PAGE_SIZE) + 1) . ' ページ目として取り込み済みです。同じリンクを保存していないか確認してください。';
			}
		}
		if (($dates[$batch] ?? '') === $last_update && ($same[$batch] ?? 0) <= count($rows) / 2) {
			return 'このページは別の内容で取り込み済みです。番号が正しければ、下の一覧で削除してから取り込んでください。';
		}
		return '';
	}

	public function delete_batch($batch) {
		$this->db->delete('jcc_mic', array('batch' => $batch));
		$this->db->delete('jcc_mic_batch', array('batch' => $batch));
	}

	public function counts($user_id) {
		$calls = $this->db->query("SELECT COUNT(DISTINCT callsign) n FROM jcc_mic WHERE batch NOT LIKE 'next:%'")->row()->n;
		$qsos = $this->db->query("SELECT COUNT(*) total, IFNULL(SUM(IFNULL(q.COL_CNTY, '') = ''), 0) no_cnty, IFNULL(SUM(IFNULL(q.COL_QTH, '') = ''), 0) no_qth
			FROM " . $this->config->item('table_name') . " q
			JOIN station_profile s ON s.station_id = q.station_id
			WHERE q.COL_DXCC = 339 AND q.COL_CALL NOT LIKE '%/%' AND s.user_id = ?", array($user_id))->row();
		return array('calls' => (int) $calls, 'total' => (int) $qsos->total, 'no_cnty' => (int) $qsos->no_cnty, 'no_qth' => (int) $qsos->no_qth);
	}
}
