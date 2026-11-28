<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * GiftcardNotifier — tells a seller what happened to their gift card sale.
 *
 * Selling a card is a wait while staff and the trading partner review it, so
 * every ending gets an inbox entry and (unless the customer opted out) an
 * email: paid to the wallet, approved for a bank transfer, not accepted, and
 * — for bank payouts — sent or returned.
 *
 * Always called AFTER the state change has been committed, and it never
 * throws: a notification problem must not undo or block a settlement.
 */
class GiftcardNotifier {

    const SALES_PATH = 'dashboard/giftcards/sell';

    private $ci;

    public function __construct() {
        $this->ci =& get_instance();
    }

    /** A sale reached CREDITED, BANK_PAYOUT or REJECTED. */
    public function sale($sale, $outcome, $amount = null, $bank_label = null) {
        try {
            if (!$sale || empty($sale->user_id)) return false;
            $id = (string)($sale->public_id ?? '');
            $card = trim((string)($sale->card_name ?? '')) ?: 'gift card';
            $money = $amount !== null ? marvy_money($amount, $sale->currency ?? null) : '';
            switch ($outcome) {
                case 'CREDITED':
                    $type = 'giftcard.sale_credited';
                    $body = 'Your '.$card.' sale '.$id.' is complete. '.$money.' has been added to your wallet.';
                    break;
                case 'BANK_PAYOUT':
                    $type = 'giftcard.sale_bank_queued';
                    $body = 'Your '.$card.' sale '.$id.' is complete. '.$money.' will be sent to your bank account'
                        .($bank_label ? ' '.$bank_label : '').' after a final check. We will tell you when it has been sent.';
                    break;
                case 'REJECTED':
                    $type = 'giftcard.sale_rejected';
                    $body = 'Your '.$card.' sale '.$id.' was not accepted, so no payment was made. '
                        .'Open a support ticket and quote '.$id.' if you think this is a mistake.';
                    break;
                default:
                    return false;
            }
            return $this->send((int)$sale->user_id, $type, $body, $id, array(
                'card' => htmlspecialchars($card, ENT_QUOTES, 'UTF-8'),
                'amount' => $money,
                'bank' => htmlspecialchars((string)$bank_label, ENT_QUOTES, 'UTF-8'),
            ));
        } catch (Throwable $e) {
            log_message('error', 'gift-card sale notification failed: '.$e->getMessage());
            return false;
        }
    }

    /** A customer bank payout was PAID / MANUAL_PAID / RETURNED / WALLET_CREDITED. */
    public function payout($row, $outcome, $sale_public_id = null) {
        try {
            if (!$row || ($row->kind ?? '') !== 'CUSTOMER' || empty($row->user_id)) return false;
            $id = (string)($sale_public_id ?: ($row->public_id ?? ''));
            $money = marvy_money($row->amount, $row->currency ?? null);
            $bank = (string)($row->bank_label ?? '');
            switch ($outcome) {
                case 'PAID':
                    $type = 'giftcard.payout_paid';
                    $body = $money.' from your gift card sale '.$id.' has been sent to your bank account'.($bank !== '' ? ' '.$bank : '').'.';
                    break;
                case 'RETURNED':
                    $type = 'giftcard.payout_returned';
                    $body = 'The bank transfer of '.$money.' for your gift card sale '.$id.' was returned. Your money is safe — '
                        .'our team is reviewing it. Please check that your payout bank account is correct.';
                    break;
                case 'WALLET_CREDITED':
                    $type = 'giftcard.sale_credited';
                    $body = 'Your gift card sale '.$id.' has been paid as wallet credit instead of a bank transfer: '.$money.' was added to your wallet.';
                    break;
                default:
                    return false;
            }
            return $this->send((int)$row->user_id, $type, $body, $id, array(
                'card' => 'gift card', 'amount' => $money,
                'bank' => htmlspecialchars($bank, ENT_QUOTES, 'UTF-8'),
            ));
        } catch (Throwable $e) {
            log_message('error', 'gift-card payout notification failed: '.$e->getMessage());
            return false;
        }
    }

    private function send($user_id, $type, $body, $sale_id, array $vars) {
        $this->ci->load->library('NotificationService');
        $res = $this->ci->notificationservice->notify($user_id, $type, $body,
            array('reference' => $sale_id, 'url' => self::SALES_PATH),
            array_merge(array(
                'sale_id' => htmlspecialchars($sale_id, ENT_QUOTES, 'UTF-8'),
                'sales_url' => function_exists('site_url') ? site_url(self::SALES_PATH) : self::SALES_PATH,
            ), $vars));
        return !empty($res['in_app']) || !empty($res['email']);
    }
}
