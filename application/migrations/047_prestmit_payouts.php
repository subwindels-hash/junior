<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Migration 047 — Prestmit bank payouts.
 *
 *  - payout_bank_accounts: a customer's verified Naira bank account, registered
 *    on the Prestmit partner profile (Prestmit resolves the holder name).
 *  - prestmit_payouts: one row per money-moving Prestmit payout. CUSTOMER rows
 *    pay a gift-card sale's proceeds to the seller's bank; TREASURY rows move
 *    the business's own partner balance to its bank.
 *  - giftcard_sales.payout_method: WALLET (spending credit, the old behaviour)
 *    or BANK. A BANK sale never touches the deposit wallet, so the deposit
 *    wallet stays non-withdrawable (see EarningsPayoutIsolationTest).
 */
class Migration_Prestmit_payouts extends CI_Migration {
    public static function tables() { return array('payout_bank_accounts', 'prestmit_payouts'); }
    public static function statements() {
        return array(
            "CREATE TABLE IF NOT EXISTS payout_bank_accounts (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              public_id CHAR(26) NOT NULL UNIQUE,
              user_id BIGINT UNSIGNED NOT NULL,
              provider_id BIGINT UNSIGNED NOT NULL,
              bank_code VARCHAR(16) NOT NULL COMMENT 'Prestmit Nigerian bank id',
              bank_name VARCHAR(120) NOT NULL,
              account_last4 CHAR(4) NOT NULL,
              account_number_encrypted TEXT NOT NULL,
              account_fingerprint CHAR(64) NOT NULL,
              verified_name VARCHAR(160) NULL COMMENT 'holder name resolved by Prestmit',
              provider_bank_account_id VARCHAR(64) NOT NULL,
              status VARCHAR(16) NOT NULL DEFAULT 'VERIFIED' COMMENT 'VERIFIED|RETIRED',
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              INDEX idx_pba_user (user_id, status, created_at),
              INDEX idx_pba_fingerprint (account_fingerprint),
              CONSTRAINT fk_pba_user FOREIGN KEY (user_id) REFERENCES users(id),
              CONSTRAINT fk_pba_provider FOREIGN KEY (provider_id) REFERENCES providers(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS prestmit_payouts (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              public_id CHAR(26) NOT NULL UNIQUE,
              kind VARCHAR(16) NOT NULL COMMENT 'CUSTOMER|TREASURY',
              provider_id BIGINT UNSIGNED NOT NULL,
              provider_url VARCHAR(255) NOT NULL,
              user_id BIGINT UNSIGNED NULL COMMENT 'CUSTOMER payouts only',
              giftcard_sale_id BIGINT UNSIGNED NULL UNIQUE,
              bank_account_id BIGINT UNSIGNED NULL,
              provider_bank_account_id VARCHAR(64) NOT NULL,
              bank_label VARCHAR(160) NOT NULL,
              amount DECIMAL(20,8) NOT NULL COMMENT 'whole naira',
              currency CHAR(3) NOT NULL DEFAULT 'NGN',
              status VARCHAR(24) NOT NULL DEFAULT 'DUE' COMMENT 'DUE|SENDING|PROCESSING|PAID|RETURNED|FAILED|MANUAL_PAID|WALLET_CREDITED',
              request_key VARCHAR(64) NULL UNIQUE COMMENT 'uniqueIdentifier of the latest send attempt',
              attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
              provider_payout_id VARCHAR(64) NULL,
              provider_status VARCHAR(32) NULL,
              last_error VARCHAR(255) NULL,
              manual_reference VARCHAR(128) NULL,
              created_by_id BIGINT UNSIGNED NULL,
              sent_by_id BIGINT UNSIGNED NULL,
              sent_at DATETIME NULL,
              last_checked_at DATETIME NULL,
              completed_at DATETIME NULL,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uq_pp_provider_payout (provider_id, provider_payout_id),
              INDEX idx_pp_status (status, last_checked_at),
              INDEX idx_pp_kind (kind, created_at),
              INDEX idx_pp_user (user_id, created_at),
              CONSTRAINT fk_pp_provider FOREIGN KEY (provider_id) REFERENCES providers(id),
              CONSTRAINT fk_pp_user FOREIGN KEY (user_id) REFERENCES users(id),
              CONSTRAINT fk_pp_sale FOREIGN KEY (giftcard_sale_id) REFERENCES giftcard_sales(id),
              CONSTRAINT fk_pp_bank FOREIGN KEY (bank_account_id) REFERENCES payout_bank_accounts(id),
              CONSTRAINT fk_pp_creator FOREIGN KEY (created_by_id) REFERENCES users(id) ON DELETE SET NULL,
              CONSTRAINT fk_pp_sender FOREIGN KEY (sent_by_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "ALTER TABLE giftcard_sales ADD COLUMN payout_method VARCHAR(16) NOT NULL DEFAULT 'WALLET',
              ADD COLUMN payout_bank_account_id BIGINT UNSIGNED NULL",
        );
    }
    public function up() { foreach (self::statements() as $sql) $this->db->query($sql); }
    public function down() {
        $this->db->query('DROP TABLE IF EXISTS prestmit_payouts');
        $this->db->query('DROP TABLE IF EXISTS payout_bank_accounts');
        $this->db->query('ALTER TABLE giftcard_sales DROP COLUMN payout_bank_account_id, DROP COLUMN payout_method');
    }
}
