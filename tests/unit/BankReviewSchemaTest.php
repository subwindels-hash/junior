<?php
use PHPUnit\Framework\TestCase;

/** Schema scaffold only: this does not exercise or enable bank verification. */
class BankReviewSchemaTest extends TestCase {
    public static function setUpBeforeClass(): void {
        if (!defined('BASEPATH')) define('BASEPATH', dirname(__DIR__, 2).'/system/');
        if (!class_exists('CI_Migration')) eval('class CI_Migration { public $db; }');
        require_once dirname(__DIR__, 2).'/application/migrations/055_Payout_bank_verification.php';
    }
    public function testSchemaHasOneCurrentRecordAndSeparateHistory() {
        $sql = implode("\n", Migration_Payout_bank_verification::statements());
        $this->assertStringContainsString('user_id BIGINT UNSIGNED NOT NULL UNIQUE', $sql);
        $this->assertStringContainsString('reviewed_fingerprint CHAR(64)', $sql);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS payout_bank_verification_history', $sql);
        $this->assertStringContainsString("DEFAULT 'PENDING'", $sql);
        $this->assertStringNotContainsString('UPDATE users', $sql);
    }
    public function testUpAndDownIssueOnlyExpectedDdl() {
        $db = new BankReviewSchemaRecorder();
        $migration = new Migration_Payout_bank_verification();
        $migration->db = $db;
        $migration->up();
        $migration->down();
        $this->assertCount(4, $db->statements);
        $this->assertSame('DROP TABLE IF EXISTS payout_bank_verification_history', $db->statements[2]);
        $this->assertSame('DROP TABLE IF EXISTS payout_bank_verifications', $db->statements[3]);
    }
}
class BankReviewSchemaRecorder {
    public $statements = array();
    public function query($sql) { $this->statements[] = $sql; return true; }
}
