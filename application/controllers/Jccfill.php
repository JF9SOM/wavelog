<?php

if ( ! defined('BASEPATH')) exit('No direct script access allowed');

/**
 * Fork-only: JCC/JCG and QTH completion for Japanese QSOs.
 *
 * Wavelog does not call the MIC (Soumu) Web-API itself, because the service
 * refuses requests from the server. The operator saves list results from their
 * own browser and uploads the files here.
 */
class Jccfill extends CI_Controller {

	/* The list file data is shared by all users, so only an admin manages it */
	private function require_admin() {
		$this->load->model('user_model');
		if (!$this->user_model->authorize(99)) {
			$this->session->set_flashdata('error', __("You're not allowed to do that!"));
			redirect('dashboard');
		}
		$this->load->model('jccfill_model');
	}

	public function index() {
		$this->require_admin();
		$data = array(
			'batches' => $this->jccfill_model->batches(),
			'pages' => $this->jccfill_model->page_status(Jccfill_model::ACTIVE),
			'staged' => $this->jccfill_model->page_status(Jccfill_model::STAGED),
			'counts' => $this->jccfill_model->counts($this->session->userdata('user_id')),
			'max_files' => (int) ini_get('max_file_uploads'),
			'page_title' => 'JCC/JCG補完',
		);
		$this->load->view('interface_assets/header', $data);
		$this->load->view('jccfill/index', $data);
		$this->load->view('interface_assets/footer', array('scripts' => array('assets/js/sections/jccfill.js')));
	}

	public function upload() {
		$this->require_admin();
		if ($this->input->method() !== 'post') {
			redirect('jccfill');
		}
		$messages = array();
		$imported = false;
		$files = $_FILES['lists'] ?? array('name' => array());
		foreach ($files['name'] as $i => $name) {
			if ($files['error'][$i] !== UPLOAD_ERR_OK || !is_uploaded_file($files['tmp_name'][$i])) {
				$messages[] = array('danger', $name . ': アップロードできませんでした。');
				continue;
			}
			list($ok, $message) = $this->jccfill_model->import(file_get_contents($files['tmp_name'][$i]), $name);
			$imported = $imported || $ok;
			$messages[] = array($ok ? 'success' : 'danger', $name . ': ' . $message);
		}
		if (empty($messages)) {
			$messages[] = array('warning', 'ファイルが選ばれていません。');
		}
		if ($imported) {
			$done = $this->jccfill_model->autofill();
			$messages[] = array('info', '自動入力: JCC/JCG番号 ' . $done['cnty'] . ' 件、QTH ' . $done['qth'] . ' 件');
		}
		$this->session->set_flashdata('jccfill', $messages);
		redirect('jccfill');
	}

	public function delete() {
		$this->require_admin();
		if ($this->input->method() === 'post') {
			$this->jccfill_model->delete_batch((string) $this->input->post('batch', true));
		}
		redirect('jccfill');
	}

	public function cancel_refresh() {
		$this->require_admin();
		if ($this->input->method() === 'post') {
			$this->jccfill_model->delete_staged();
		}
		redirect('jccfill');
	}

	/** Run by the cron manager */
	public function autofill() {
		$this->load->helper('cronauth');
		if (!cronauth_allowed(99)) {
			$this->output->set_status_header(403);
			exit();
		}
		$this->load->model('cron_model');
		$this->cron_model->set_last_run($this->router->class . '_' . $this->router->method);
		$this->load->model('jccfill_model');
		$done = $this->jccfill_model->autofill();
		echo 'JCC/JCG autofill: ' . $done['cnty'] . ' numbers, ' . $done['qth'] . " QTHs filled\n";
	}
}
