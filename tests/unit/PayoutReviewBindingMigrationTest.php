<?php
use PHPUnit\Framework\TestCase;

/** Exercises idempotent migration control flow; not a real MySQL upgrade. */
class PayoutReviewBindingMigrationTest extends TestCase {
    public static function setUpBeforeClass(): void {
        if (!defined('BASEPATH')) define('BASEPATH', dirname(__DIR__, 2).'/system/');
        if (!class_exists('CI_Migration')) eval('class CI_Migration { public $db; }');
        require_once dirname(__DIR__, 2).'/application/migrations/057_Payout_review_binding.php';
    }
    public function testUpIsRepeatableAndRollbackRemovesOnlyNewColumns() {
        $db = new PayoutReviewBindingRecorder();
        $migration = new Migration_Payout_review_binding();
        $migration->db = $db;
        $migration->up();
        $migration->up();
        $this->assertCount(2, $db->statements);
        $this->assertTrue($db->columns['payout_requests']);
        $this->assertTrue($db->columns['prestmit_payouts']);
        $migration->down();
        $migration->down();
        $this->assertCount(4, $db->statements);
        $this->assertFalse($db->columns['payout_requests']);
        $this->assertFalse($db->columns['prestmit_payouts']);
    }
    public function testUpgradeFileDoesNotBackfillPayouts() {
        $sql = file_get_contents(dirname(__DIR__, 2).'/database/upgrade-057-payout-review-binding.sql');
        $this->assertStringContainsString('MIN(version) IN (56,57)', $sql);
        $this->assertStringContainsString('bank_review_history_id BIGINT UNSIGNED NULL', $sql);
        $this->assertStringNotContainsString('UPDATE payout_requests', $sql);
        $this->assertStringNotContainsString('UPDATE prestmit_payouts', $sql);
    }
}
class PayoutReviewBindingRecorder {
    public $columns = array('payout_requests' => false, 'prestmit_payouts' => false);
    public $statements = array();
    public function field_data($table) {
        return $this->columns[$table] ? array((object)array('name' => 'bank_review_history_id')) : array();
    }
    public function query($sql) {
        $this->statements[] = $sql;
        if (preg_match('/ALTER TABLE (\w+) (ADD|DROP) COLUMN/i', $sql, $m)) $this->columns[$m[1]] = strtoupper($m[2]) === 'ADD';
        return true;
    }
}
