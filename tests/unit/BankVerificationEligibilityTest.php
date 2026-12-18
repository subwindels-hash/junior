<?php
use PHPUnit\Framework\TestCase;
require_once dirname(__DIR__).'/_support/IntegrationHarness.php';

/** The isolated eligibility primitive; payout paths are not yet wired to it. */
class BankVerificationEligibilityTest extends TestCase {
    private $app;
    private $owner;
    private $reviewer;

    public static function setUpBeforeClass(): void {
        if (!class_exists('CI_Model')) eval('#[AllowDynamicProperties] class CI_Model { public $db; }');
        if (!function_exists('get_instance')) eval('function &get_instance(){ return $GLOBALS["__fake_ci"]; }');
        if (!function_exists('log_message')) eval('function log_message($level,$message){}');
        require_once dirname(__DIR__, 2).'/application/core/MY_Model.php';
        require_once dirname(__DIR__, 2).'/application/helpers/marvy_helper.php';
    }
    protected function setUp(): void {
        $this->app = new IntegrationHarness();
        $this->app->seed_minimal();
        $this->owner = $this->app->register('bank_owner', 'bank-owner@example.test');
        $this->reviewer = $this->app->register('bank_reviewer', 'bank-reviewer@example.test', 'Str0ng!pass1', 'SUPER_ADMIN');
        $this->app->library('BankVerificationService');
    }
    private function typedReview() {
        $enc = $this->app->encryptionservice->encrypt('0123456789');
        $this->app->db->where('id', $this->owner->id)->update('users', array(
            'payout_bank_name' => 'Test Bank', 'payout_account_name' => 'Ada Seller',
            'payout_account_last4' => '6789', 'payout_account_encrypted' => $enc));
        $fingerprint = $this->app->bankverificationservice->fingerprint('TYPED', 0, 'Test Bank',
            '0123456789', 'Ada Seller', 'Test Bank');
        $this->app->db->insert('payout_bank_verifications', array('user_id' => $this->owner->id,
            'account_source' => 'TYPED', 'status' => 'VERIFIED', 'reviewed_by_id' => $this->reviewer->id,
            'reviewed_at' => gmdate('Y-m-d H:i:s'), 'reviewed_fingerprint' => $fingerprint));
    }
    public function testUnreviewedAndSelfReviewedAccountsAreNotEligible() {
        $this->assertNull($this->app->bankverificationservice->verified_destination($this->owner->id));
        $this->typedReview();
        $this->app->db->where('user_id', $this->owner->id)->update('payout_bank_verifications',
            array('reviewed_by_id' => $this->owner->id));
        $this->assertNull($this->app->bankverificationservice->verified_destination($this->owner->id));
    }
    public function testTypedAccountIsEligibleOnlyWhileExactDetailsMatch() {
        $this->typedReview();
        $destination = $this->app->bankverificationservice->verified_destination($this->owner->id);
        $this->assertSame('0123456789', $destination['number']);
        $this->assertNull($this->app->bankverificationservice->verified_destination($this->owner->id, 1));
        $this->app->db->where('id', $this->owner->id)->update('users', array('payout_account_name' => 'Another Name'));
        $this->assertNull($this->app->bankverificationservice->verified_destination($this->owner->id));
    }
    public function testSavingTypedDetailsInvalidatesApprovalEvenIfReverted() {
        $this->typedReview();
        $this->app->library('PayoutService');
        $svc = $this->app->payoutservice;
        $input = array('bank_name' => 'Test Bank', 'account_number' => '0123456789', 'account_name' => 'Changed Name');
        $this->assertTrue($svc->save_bank_details($this->owner, $input)['ok']);
        $this->assertSame('PENDING', $this->app->db->get('payout_bank_verifications')->row()->status);
        $this->assertNull($this->app->bankverificationservice->verified_destination($this->owner->id));
        $input['account_name'] = 'Ada Seller';
        $this->assertTrue($svc->save_bank_details($this->owner, $input)['ok']);
        $this->assertNull($this->app->bankverificationservice->verified_destination($this->owner->id));
        $this->assertCount(2, $this->app->db->where('action', 'ACCOUNT_SAVED')->get('payout_bank_verification_history')->result());
    }
    public function testNonVerifiedStatusIsAlwaysBlocked() {
        $this->typedReview();
        foreach (array('PENDING', 'REQUIRES_REVIEW', 'REJECTED', 'REVOKED') as $status) {
            $this->app->db->where('user_id', $this->owner->id)->update('payout_bank_verifications', array('status' => $status));
            $this->assertNull($this->app->bankverificationservice->verified_destination($this->owner->id));
        }
    }
    public function testProviderAccountIsPinnedAndAnyProviderTargetChangeInvalidatesIt() {
        $enc = $this->app->encryptionservice->encrypt('0123456789');
        $this->app->db->insert('payout_bank_accounts', array(
            'public_id' => marvy_public_id(), 'user_id' => $this->owner->id, 'provider_id' => 1,
            'bank_code' => '66', 'bank_name' => 'Test Bank', 'account_last4' => '6789',
            'account_number_encrypted' => $enc, 'account_fingerprint' => str_repeat('a', 64),
            'verified_name' => 'Ada Seller', 'provider_bank_account_id' => '501', 'status' => 'VERIFIED'));
        $id = $this->app->db->insert_id();
        $fingerprint = $this->app->bankverificationservice->fingerprint('PROVIDER', $id, '66',
            '0123456789', 'Ada Seller', 'Test Bank', 1, '501');
        $this->app->db->insert('payout_bank_verifications', array('user_id' => $this->owner->id,
            'account_source' => 'PROVIDER', 'bank_account_id' => $id, 'status' => 'VERIFIED',
            'reviewed_by_id' => $this->reviewer->id, 'reviewed_at' => gmdate('Y-m-d H:i:s'),
            'reviewed_fingerprint' => $fingerprint));
        $this->assertNotNull($this->app->bankverificationservice->verified_destination($this->owner->id, $id));
        $this->app->authservice = new BankReviewTestAuth();
        $this->app->authservice->actor = $this->reviewer;
        $this->app->authservice->allowed = true;
        $preview = $this->app->bankverificationservice->review_preview($this->owner->id, 'PROVIDER', $id);
        $revealed = $this->app->bankverificationservice->reveal_for_review($this->owner->id, 'PROVIDER', $id, $preview['fingerprint'], (string)$preview['history_id']);
        $this->assertSame('0123456789', $revealed['number']);
        $other = $this->app->register('other_bank', 'other-bank@example.test');
        $this->assertNull($this->app->bankverificationservice->reveal_for_review($other->id, 'PROVIDER', $id, $preview['fingerprint'], (string)$preview['history_id']));
        $this->assertNull($this->app->bankverificationservice->verified_destination($this->owner->id, $id + 1));
        $this->app->db->where('id', $id)->update('payout_bank_accounts', array('provider_bank_account_id' => '502'));
        $this->assertNull($this->app->bankverificationservice->verified_destination($this->owner->id, $id));
    }
    private function reviewableTypedAccount() {
        $this->app->db->where('id', $this->owner->id)->update('users', array(
            'payout_bank_name' => 'Test Bank', 'payout_account_name' => 'Ada Seller',
            'payout_account_last4' => '6789',
            'payout_account_encrypted' => $this->app->encryptionservice->encrypt('0123456789')));
        $this->app->authservice = new BankReviewTestAuth();
        $this->app->authservice->actor = $this->reviewer;
        $this->app->authservice->allowed = true;
    }
    public function testCustomerPublicStatusTracksExactAdministratorReviewAndResetsOnChange() {
        $this->reviewableTypedAccount();
        $this->app->library('PayoutService');
        $payout = $this->app->payoutservice;
        $this->assertFalse($payout->bank_details_public($this->owner->id)['admin_verified']);
        $svc = $this->app->bankverificationservice;
        $preview = $svc->review_preview($this->owner->id, 'TYPED');
        $this->assertTrue($svc->review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], 'VERIFY', '', null, $preview['history_id'])['ok']);
        $public = $payout->bank_details_public($this->owner->id);
        $this->assertTrue($public['admin_verified']);
        $this->assertArrayNotHasKey('number', $public);
        $this->assertSame('6789', $public['last4']);
        $this->app->db->where('id', $this->owner->id)->update('users', array('payout_bank_name'=>'Another Bank'));
        $this->assertFalse($payout->bank_details_public($this->owner->id)['admin_verified']);
        $this->app->db->where('id', $this->owner->id)->update('users', array('payout_bank_name'=>'Test Bank', 'payout_account_name'=>'Another Holder'));
        $this->assertFalse($payout->bank_details_public($this->owner->id)['admin_verified']);
        $this->app->db->where('id', $this->owner->id)->update('users', array('payout_account_name'=>'Ada Seller',
            'payout_account_encrypted'=>$this->app->encryptionservice->encrypt('1123456789')));
        $this->assertFalse($payout->bank_details_public($this->owner->id)['admin_verified']);
        $saved = $payout->save_bank_details($this->owner, array('bank_name'=>'Test Bank',
            'account_number'=>'0123456789', 'account_name'=>'Ada Seller'));
        $this->assertTrue($saved['ok']);
        $this->assertFalse($payout->bank_details_public($this->owner->id)['admin_verified']);
        $this->assertSame('PENDING', $this->app->db->where('user_id', $this->owner->id)->get('payout_bank_verifications')->row()->status);
    }

    public function testReviewValidationExplainsMissingReasonAndNeverInfersApproval() {
        $this->reviewableTypedAccount();
        $svc = $this->app->bankverificationservice;
        $preview = $svc->review_preview($this->owner->id, 'TYPED');
        $missing = $svc->review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], '', '');
        $this->assertFalse($missing['ok']);
        $this->assertStringContainsString('valid bank review action', $missing['error']);
        foreach (array('REJECT', 'REQUEST_CORRECTION', 'REVOKE') as $action) {
            $result = $svc->review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], $action, ' ');
            $this->assertFalse($result['ok']);
            $this->assertStringContainsString('Enter a reason', $result['error']);
        }
        $this->assertTrue($svc->review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], 'VERIFY', '', null, $preview['history_id'])['ok']);
    }
    public function testReviewRequiresPermissionAndCannotReviewOwnAccount() {
        $this->reviewableTypedAccount();
        $svc = $this->app->bankverificationservice;
        $preview = $svc->review_preview($this->owner->id, 'TYPED');
        $this->assertNotNull($preview);
        $this->assertArrayNotHasKey('number', $preview);
        $this->assertSame('6789', $preview['last4']);
        $this->app->authservice->allowed = false;
        $this->assertFalse($svc->review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], 'VERIFY')['ok']);
        $this->app->authservice->allowed = true;
        $this->app->authservice->actor = $this->owner;
        $this->assertFalse($svc->review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], 'VERIFY')['ok']);
        $this->assertCount(0, $this->app->db->get('payout_bank_verification_history')->result());
    }
    public function testReviewWritesHistoryAuditAndRejectsStalePreview() {
        $this->reviewableTypedAccount();
        $svc = $this->app->bankverificationservice;
        $preview = $svc->review_preview($this->owner->id, 'TYPED');
        $this->app->db->where('id', $this->owner->id)->update('users', array('payout_account_name' => 'Changed Name'));
        $this->assertFalse($svc->review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], 'VERIFY')['ok']);
        $this->assertCount(0, $this->app->db->get('payout_bank_verifications')->result());
        $preview = $svc->review_preview($this->owner->id, 'TYPED');
        $result = $svc->review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], 'VERIFY', '', 'request-123');
        $this->assertTrue($result['ok']);
        $this->assertNotNull($svc->verified_destination($this->owner->id));
        $history = $this->app->db->get('payout_bank_verification_history')->result();
        $this->assertCount(1, $history);
        $this->assertSame('VERIFY', $history[0]->action);
        $this->assertSame('request-123', $history[0]->request_id);
        $this->assertCount(1, $this->app->db->where('action', 'payout.bank_account.review_verify')->get('audit_logs')->result());
        $this->assertFalse($svc->review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], 'REJECT')['ok']);
        $this->assertTrue($svc->review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], 'REQUEST_CORRECTION', 'Please correct the name')['ok']);
        $this->assertNull($svc->verified_destination($this->owner->id));
        $this->assertSame('REQUIRES_REVIEW', $this->app->db->get('payout_bank_verifications')->row()->status);
        $this->assertCount(2, $this->app->db->get('payout_bank_verification_history')->result());
    }
    public function testRejectAndRevokeRequireReasonsAndNotify() {
        $this->reviewableTypedAccount();
        $svc = $this->app->bankverificationservice;
        $preview = $svc->review_preview($this->owner->id, 'TYPED');
        $fp = $preview['fingerprint'];
        $this->assertFalse($svc->review($this->owner->id, 'TYPED', 0, $fp, 'REVOKE', 'Reason')['ok']);
        $this->assertTrue($svc->review($this->owner->id, 'TYPED', 0, $fp, 'VERIFY')['ok']);
        $this->assertFalse($svc->review($this->owner->id, 'TYPED', 0, $fp, 'REVOKE')['ok']);
        $this->assertTrue($svc->review($this->owner->id, 'TYPED', 0, $fp, 'REVOKE', 'No longer valid')['ok']);
        $this->assertNull($svc->verified_destination($this->owner->id));
        $this->assertTrue($svc->review($this->owner->id, 'TYPED', 0, $fp, 'REJECT', 'Name mismatch')['ok']);
        $this->assertSame('REJECTED', $this->app->db->get('payout_bank_verifications')->row()->status);
        $this->assertCount(1, $this->app->db->where('type', 'bank_account.verified')->get('notifications')->result());
        $this->assertCount(1, $this->app->db->where('type', 'bank_account.revoked')->get('notifications')->result());
        $this->assertCount(1, $this->app->db->where('type', 'bank_account.rejected')->get('notifications')->result());
    }
    public function testAccountSaveNotifiesOnlyActiveSuperAdminsWithoutBankSecrets() {
        $second = $this->app->register('second_super', 'second-super@example.test', 'Str0ng!pass1', 'SUPER_ADMIN');
        $suspended = $this->app->register('suspended_super', 'suspended-super@example.test', 'Str0ng!pass1', 'SUPER_ADMIN');
        $admin = $this->app->register('ordinary_admin', 'ordinary-admin@example.test', 'Str0ng!pass1', 'ADMIN');
        $this->app->db->where('id', $suspended->id)->update('users', array('status' => 'SUSPENDED'));
        $this->app->library('PayoutService');
        $input = array('bank_name' => 'Private Bank', 'account_number' => '0123456789', 'account_name' => 'Ada Seller');
        $this->assertTrue($this->app->payoutservice->save_bank_details($this->owner, $input)['ok']);
        $notes = $this->app->db->where('type', 'bank_account.review_needed')->get('notifications')->result();
        $this->assertCount(2, $notes);
        $ids = array_map(function ($note) { return (int)$note->user_id; }, $notes);
        $this->assertContains((int)$this->reviewer->id, $ids);
        $this->assertContains((int)$second->id, $ids);
        $this->assertNotContains((int)$suspended->id, $ids);
        $this->assertNotContains((int)$admin->id, $ids);
        foreach ($notes as $note) {
            $this->assertStringNotContainsString('0123456789', json_encode($note));
            $this->assertStringNotContainsString('Ada Seller', json_encode($note));
            $data = json_decode($note->data, true);
            $this->assertSame($this->owner->public_id, $data['customer_public_id']);
        }
        $input['account_name'] = 'Updated Holder';
        $this->assertTrue($this->app->payoutservice->save_bank_details($this->owner, $input)['ok']);
        $this->assertCount(4, $this->app->db->where('type', 'bank_account.review_needed')->get('notifications')->result());
        $input['account_number'] = 'bad';
        $this->assertFalse($this->app->payoutservice->save_bank_details($this->owner, $input)['ok']);
        $this->assertCount(4, $this->app->db->where('type', 'bank_account.review_needed')->get('notifications')->result());
    }
    public function testNotificationDeliveryFailureDoesNotUndoAccountSave() {
        $this->app->library('PayoutService');
        $this->app->notificationservice = new BankReviewFailingNotification();
        $res = $this->app->payoutservice->save_bank_details($this->owner, array(
            'bank_name' => 'Test Bank', 'account_number' => '0123456789', 'account_name' => 'Ada Seller'));
        $this->assertTrue($res['ok']);
        $this->assertSame('PENDING', $this->app->db->get('payout_bank_verifications')->row()->status);
    }
    public function testStalePreviewCannotUndoANewerSaveOrReview() {
        $this->reviewableTypedAccount();
        $svc = $this->app->bankverificationservice;
        $preview = $svc->review_preview($this->owner->id, 'TYPED');
        $this->app->library('PayoutService');
        $save = $this->app->payoutservice->save_bank_details($this->owner, array(
            'bank_name' => 'Test Bank', 'account_number' => '0123456789', 'account_name' => 'Ada Seller'));
        $this->assertTrue($save['ok']);
        $this->assertFalse($svc->review($this->owner->id, 'TYPED', 0, $preview['fingerprint'],
            'VERIFY', '', null, (string)$preview['history_id'])['ok']);
        $fresh = $svc->review_preview($this->owner->id, 'TYPED');
        $this->assertTrue($svc->review($this->owner->id, 'TYPED', 0, $fresh['fingerprint'],
            'VERIFY', '', null, (string)$fresh['history_id'])['ok']);
        $this->assertFalse($svc->review($this->owner->id, 'TYPED', 0, $fresh['fingerprint'],
            'REJECT', 'Stale review', null, (string)$fresh['history_id'])['ok']);
    }
    public function testBindingUsesTheExactLatestAuthorizedReviewEvent() {
        $this->reviewableTypedAccount();
        $svc = $this->app->bankverificationservice;
        $preview = $svc->review_preview($this->owner->id, 'TYPED');
        $this->assertNull($svc->verified_binding($this->owner->id));
        $this->assertTrue($svc->review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], 'VERIFY')['ok']);
        $first = $svc->verified_binding($this->owner->id);
        $this->assertNotNull($first);
        $this->assertGreaterThan(0, $first['review_history_id']);
        $this->assertTrue($svc->review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], 'REVOKE', 'No longer valid')['ok']);
        $this->assertNull($svc->verified_binding($this->owner->id));
        $this->assertTrue($svc->review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], 'VERIFY')['ok']);
        $second = $svc->verified_binding($this->owner->id);
        $this->assertNotNull($second);
        $this->assertNotSame($first['review_history_id'], $second['review_history_id']);
    }
    public function testFullAccountRevealRequiresPermissionAndAuditsWithoutTheNumber() {
        $this->reviewableTypedAccount();
        $svc = $this->app->bankverificationservice;
        $preview = $svc->review_preview($this->owner->id, 'TYPED');
        $details = $svc->reveal_for_review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], (string)$preview['history_id'], 'req-reveal');
        $this->assertSame('0123456789', $details['number']);
        $logs = $this->app->db->where('action', 'payout.bank_account.revealed')->get('audit_logs')->result();
        $this->assertCount(1, $logs);
        $this->assertSame('req-reveal', $logs[0]->request_id);
        $this->assertStringNotContainsString('0123456789', json_encode($logs[0]));
        $staff = clone $this->reviewer;
        $staff->role = 'STAFF';
        $this->app->authservice->actor = $staff;
        $this->assertNull($svc->reveal_for_review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], (string)$preview['history_id']));
        $this->app->authservice->actor = $this->reviewer;
        $this->app->authservice->allowed = false;
        $this->assertNull($svc->reveal_for_review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], (string)$preview['history_id']));
        $this->app->authservice->allowed = true;
        $this->app->authservice->actor = $this->owner;
        $this->assertNull($svc->reveal_for_review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], (string)$preview['history_id']));
        $this->app->authservice->actor = $this->reviewer;
        $this->app->db->where('id', $this->owner->id)->update('users', array('payout_account_name' => 'Changed Name'));
        $this->assertNull($svc->reveal_for_review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], (string)$preview['history_id']));
        $this->assertCount(1, $this->app->db->where('action', 'payout.bank_account.revealed')->get('audit_logs')->result());
    }
    public function testFullAccountRevealFailsClosedIfAuditFails() {
        $this->reviewableTypedAccount();
        $svc = $this->app->bankverificationservice;
        $preview = $svc->review_preview($this->owner->id, 'TYPED');
        $this->app->Audit_log_model = new BankReviewFailingAudit();
        $this->assertNull($svc->reveal_for_review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], (string)$preview['history_id']));
    }
    public function testAuditFailureRollsBackReviewAndHistory() {
        $this->reviewableTypedAccount();
        $svc = $this->app->bankverificationservice;
        $preview = $svc->review_preview($this->owner->id, 'TYPED');
        $this->app->Audit_log_model = new BankReviewFailingAudit();
        $this->assertFalse($svc->review($this->owner->id, 'TYPED', 0, $preview['fingerprint'], 'VERIFY')['ok']);
        $this->assertCount(0, $this->app->db->get('payout_bank_verifications')->result());
        $this->assertCount(0, $this->app->db->get('payout_bank_verification_history')->result());
    }
    public function testFingerprintIncludesProviderDestinationAndAvoidsDelimiterCollisions() {
        $svc = $this->app->bankverificationservice;
        $a = $svc->fingerprint('PROVIDER', 1, 'a|b', '0123456789', 'C', 'Bank', 9, '10');
        $b = $svc->fingerprint('PROVIDER', 1, 'a', '0123456789', 'b|C', 'Bank', 9, '10');
        $this->assertNotSame($a, $b);
        $this->assertNotSame($a, $svc->fingerprint('PROVIDER', 1, 'a|b', '0123456789', 'C', 'Bank', 9, '11'));
    }
}

class BankReviewTestAuth {
    public $actor;
    public $allowed = false;
    public function user() { return $this->actor; }
    public function can($permission) { return $permission === 'users.verify_bank' && $this->allowed; }
}

class BankReviewFailingAudit {
    public function record(...$args) { return false; }
}

class BankReviewFailingNotification {
    public function notify_bank_review_needed(...$args) { throw new RuntimeException('delivery failed'); }
}
