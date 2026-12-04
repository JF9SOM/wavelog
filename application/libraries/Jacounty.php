<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Resolves a Japanese amateur station's licensed location, as written in the
 * MIC (Soumu) radio station search Web-API, to a JCC / JCG / ward number.
 *
 * This class does no network access.
 */
class Jacounty {

	/* Hokkaido has several districts sharing one name; the town decides which */
	private $hokkaido_towns = array(
		'虻田(後志)' => array('ニセコ町', '真狩村', '留寿都村', '喜茂別町', '京極町', '倶知安町'),
		'虻田(胆振)' => array('豊浦町', '洞爺湖町'),
		'雨竜(空知)' => array('妹背牛町', '秩父別町', '雨竜町', '北竜町', '沼田町'),
		'雨竜(上川)' => array('幌加内町'),
		'上川(上川)' => array('鷹栖町', '東神楽町', '当麻町', '比布町', '愛別町', '上川町', '東川町', '美瑛町', '和寒町', '剣淵町', '下川町'),
		'上川(十勝)' => array('新得町', '清水町'),
		'空知(空知)' => array('南幌町', '奈井江町', '上砂川町'),
		'空知(上川)' => array('上富良野町', '中富良野町', '南富良野町'),
		'天塩(留萌)' => array('遠別町', '天塩町'),
		'天塩(宗谷)' => array('豊富町', '幌延町'),
		'中川(上川)' => array('美深町', '音威子府村', '中川町'),
		'中川(十勝)' => array('幕別町', '池田町', '豊頃町', '本別町'),
		'勇払(胆振)' => array('厚真町', '安平町', 'むかわ町'),
		'勇払(上川)' => array('占冠村'),
	);

	/* Tokyo islands have no district; they are counted by subprefecture */
	private $tokyo_islands = array(
		'10004' => array('大島町', '利島村', '新島村', '神津島村'),
		'10005' => array('三宅村', '御蔵島村'),
		'10006' => array('八丈町', '青ヶ島村'),
		'10007' => array('小笠原村'),
	);

	private $dir;
	private $data = array();

	public function __construct($params = array()) {
		$this->dir = isset($params['dir']) ? $params['dir'] : FCPATH . 'assets/json/japan_award';
	}

	/**
	 * The place a JCC / JCG / ward number stands for, in Japanese. A county
	 * (gun) number gives only the gun: it does not say which town.
	 *
	 * @return string e.g. '静岡県静岡市葵区' or '福井県丹生郡', '' if the number is unknown
	 */
	public function name_of($cnty) {
		if (!preg_match('/^\d{4,6}$/', $cnty)) {
			return '';
		}
		$pref = $this->pref_name(substr($cnty, 0, 2));
		if ($pref === '') {
			return '';
		}
		if (strlen($cnty) === 5) {
			$gun = $this->load('jcg_list')[$cnty]['ja_name'] ?? '';
			if ($gun === '') {
				return '';
			}
			// Tokyo islands are listed by subprefecture, which needs no suffix
			if (isset($this->tokyo_islands[$cnty])) {
				return $pref . $gun;
			}
			// Hokkaido tells districts of one name apart in brackets
			return $pref . preg_replace('/[(（].*$/u', '', $gun) . '郡';
		}
		$jcc = $this->load('jcc_list');
		if (strlen($cnty) === 4) {
			// 1001 is the old single number of the 23 wards of Tokyo
			return ($cnty !== '1001' && isset($jcc[$cnty])) ? $pref . $jcc[$cnty]['ja_name'] . '市' : '';
		}
		// The 23 special wards are listed with the cities, not with the wards
		if (substr($cnty, 0, 4) === '1001') {
			return isset($jcc[$cnty]) ? $pref . $jcc[$cnty]['ja_name'] . '区' : '';
		}
		$city = $jcc[substr($cnty, 0, 4)]['ja_name'] ?? '';
		$ward = $this->load('ku_list')[$cnty]['ja_name'] ?? '';
		return ($city !== '' && $ward !== '') ? $pref . $city . '市' . $ward . '区' : '';
	}

	private function pref_name($state) {
		$name = $this->load('pref_list')[$state]['ja_name'] ?? '';
		if ($name === '' || $name === '北海道') {
			return $name;
		}
		return $name . (($name === '東京') ? '都' : (($name === '大阪' || $name === '京都') ? '府' : '県'));
	}

	/**
	 * @return array|null ['state' => '14', 'cnty' => '1405' or ''], null if no prefecture matched
	 */
	public function resolve_location($location) {
		$location = $this->normalize($location);
		$state = '';
		$rest = '';
		foreach ($this->load('pref_list') as $code => $pref) {
			$code = str_pad((string) $code, 2, '0', STR_PAD_LEFT);
			$name = $this->pref_name($code);
			if (strpos($location, $name) === 0) {
				$state = $code;
				$rest = substr($location, strlen($name));
				break;
			}
		}
		if ($state === '') {
			return null;
		}
		return array('state' => $state, 'cnty' => $this->resolve_municipality($state, $rest));
	}

	private function resolve_municipality($state, $rest) {
		if ($state === '10') {
			// The 23 special wards are listed with the cities, not with the wards
			$ward = $this->find_ward('1001', $rest, 'jcc_list');
			if ($ward !== '') {
				return $ward;
			}
			foreach ($this->tokyo_islands as $code => $towns) {
				foreach ($towns as $town) {
					$town = $this->normalize($town);
					if (substr($rest, -strlen($town)) === $town) {
						return (string) $code;
					}
				}
			}
		}

		$best = '';
		$best_length = 0;
		foreach (array('jcc_list' => '市', 'jcg_list' => '郡') as $list => $suffix) {
			foreach ($this->load($list) as $code => $entry) {
				$code = str_pad((string) $code, $list === 'jcc_list' ? 4 : 5, '0', STR_PAD_LEFT);
				if ($entry['deleted'] || substr($code, 0, 2) !== $state || ($list === 'jcc_list' && strlen($code) !== 4)) {
					continue;
				}
				$name = $this->normalize($entry['ja_name']);
				$town_list = null;
				if ($list === 'jcg_list' && isset($this->hokkaido_towns[$name])) {
					$town_list = $this->hokkaido_towns[$name];
					$name = substr($name, 0, strpos($name, '('));
				}
				$prefix = $name . $suffix;
				if (strpos($rest, $prefix) !== 0 || strlen($prefix) <= $best_length) {
					continue;
				}
				if ($town_list !== null && !in_array(substr($rest, strlen($prefix)), array_map(array($this, 'normalize'), $town_list), true)) {
					continue;
				}
				$best = $code;
				$best_length = strlen($prefix);
				if ($list === 'jcc_list' && !empty($entry['designated_city'])) {
					$ward = $this->find_ward($code, substr($rest, strlen($prefix)));
					if ($ward !== '') {
						$best = $ward;
					}
				}
			}
		}
		return $best;
	}

	private function find_ward($city_code, $rest, $list = 'ku_list') {
		foreach ($this->load($list) as $code => $entry) {
			$code = str_pad((string) $code, 6, '0', STR_PAD_LEFT);
			if (!$entry['deleted'] && substr($code, 0, 4) === $city_code && $rest === $this->normalize($entry['ja_name']) . '区') {
				return $code;
			}
		}
		return '';
	}

	/* The data files and the API do not agree on small ke or bracket width */
	private function normalize($s) {
		return str_replace(array('ヶ', '（', '）', ' ', '　'), array('ケ', '(', ')', '', ''), trim($s));
	}

	private function load($name) {
		if (!isset($this->data[$name])) {
			$this->data[$name] = json_decode(file_get_contents($this->dir . '/' . $name . '.json'), true);
		}
		return $this->data[$name];
	}
}
