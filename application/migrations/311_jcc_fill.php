<?php

defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Fork-only: filling the county (JCC/JCG number) and QTH of Japanese QSOs
 */
class Migration_jcc_fill extends CI_Migration {

	public function up() {
		if (!$this->db->table_exists('jcc_fill_log')) {
			$this->dbforge->add_field(array(
				'id' => array('type' => 'INT', 'unsigned' => TRUE, 'auto_increment' => TRUE),
				'qso_id' => array('type' => 'BIGINT'),
				'source' => array('type' => 'VARCHAR', 'constraint' => 10),
				'old_state' => array('type' => 'VARCHAR', 'constraint' => 64, 'null' => TRUE),
				'old_cnty' => array('type' => 'VARCHAR', 'constraint' => 64, 'null' => TRUE),
				'new_state' => array('type' => 'VARCHAR', 'constraint' => 64, 'null' => TRUE),
				'new_cnty' => array('type' => 'VARCHAR', 'constraint' => 64),
				'created' => array('type' => 'DATETIME'),
			));
			$this->dbforge->add_key('id', TRUE);
			$this->dbforge->add_key('qso_id');
			$this->dbforge->create_table('jcc_fill_log');
		}

		if (!$this->db->field_exists('new_qth', 'jcc_fill_log')) {
			$this->dbforge->add_column('jcc_fill_log', array(
				'old_qth' => array('type' => 'VARCHAR', 'constraint' => 128, 'null' => TRUE),
				'new_qth' => array('type' => 'VARCHAR', 'constraint' => 128, 'null' => TRUE),
			));
		}

		// One row per uploaded list file of the MIC search
		if (!$this->db->table_exists('jcc_mic_batch')) {
			$this->dbforge->add_field(array(
				'batch' => array('type' => 'VARCHAR', 'constraint' => 40),
				'paged' => array('type' => 'TINYINT'),
				'start_no' => array('type' => 'INT'),
				'total' => array('type' => 'INT'),
				'records' => array('type' => 'INT'),
				'last_update' => array('type' => 'DATE'),
				'imported' => array('type' => 'DATETIME'),
			));
			$this->dbforge->add_key('batch', TRUE);
			$this->dbforge->create_table('jcc_mic_batch');
		}

		// Callsign to licensed location, taken from those files
		if (!$this->db->table_exists('jcc_mic')) {
			$this->dbforge->add_field(array(
				'id' => array('type' => 'INT', 'unsigned' => TRUE, 'auto_increment' => TRUE),
				'batch' => array('type' => 'VARCHAR', 'constraint' => 40),
				'callsign' => array('type' => 'VARCHAR', 'constraint' => 16),
				'location' => array('type' => 'VARCHAR', 'constraint' => 100),
				'state' => array('type' => 'VARCHAR', 'constraint' => 2),
				'cnty' => array('type' => 'VARCHAR', 'constraint' => 6),
			));
			$this->dbforge->add_key('id', TRUE);
			$this->dbforge->add_key('batch');
			$this->dbforge->add_key('callsign');
			$this->dbforge->create_table('jcc_mic');
		}

		if ($this->db->table_exists('cron') && $this->db->where('id', 'jccfill_autofill')->count_all_results('cron') == 0) {
			$this->db->insert('cron', array(
				'id' => 'jccfill_autofill',
				'enabled' => '1',
				'status' => 'pending',
				'description' => 'Fill JCC/JCG and QTH of Japanese QSOs',
				'function' => 'index.php/jccfill/autofill',
				'expression' => '*/5 * * * *',
				'last_run' => null,
				'next_run' => null,
				'modified' => date('Y-m-d H:i:s'),
			));
		}
	}

	public function down() {
		$this->db->delete('cron', array('id' => 'jccfill_autofill'));
		$this->dbforge->drop_table('jcc_mic', TRUE);
		$this->dbforge->drop_table('jcc_mic_batch', TRUE);
		$this->dbforge->drop_table('jcc_fill_log', TRUE);
	}
}
