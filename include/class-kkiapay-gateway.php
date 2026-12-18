<?php
/**
 * KKiapay Gateway Class
 * 
 * Handles API communication with KKiapay service
 * Similar to WooCommerce plugin but adapted for GiveWP
 */

namespace KkiapayGive;

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Constants
 */
final class Constants {
    const BASE_URL = "https://api.kkiapay.me";
    const SANDBOX_URL = "https://api-sandbox.kkiapay.me";
}

/**
 * Transaction Status Constants
 */
final class STATUS {
    const SUCCESS = "SUCCESS";
    const INVALID_TRANSACTION = "INVALID_TRANSACTION";
    const INVALID_TRANSACTION_TYPE = "INVALID_TRANSACTION_TYPE";
    const TRANSACTION_NOT_FOUND = "TRANSACTION_NOT_FOUND";
    const TRANSACTION_NOT_ELIGIBLE = "TRANSACTION_NOT_ELIGIBLE";
    const INSUFFICIENT_FUND = "INSUFFICIENT_FUND";
    const PENDING = "PENDING";
    const FAILED = "FAILED";
}

/**
 * KKiapay Gateway Class
 */
class KkiapayGateway {
    
    /**
     * Public API key
     * @var string
     */
    private $public_key;
    
    /**
     * Private API key
     * @var string
     */
    private $private_key;
    
    /**
     * Secret key
     * @var string
     */
    private $secret;
    
    /**
     * Sandbox mode
     * @var bool
     */
    private $sandbox;
    
    /**
     * Constructor
     * 
     * @param string $public_key Public API key
     * @param string $private_key Private API key
     * @param string|null $secret Secret key
     * @param bool $sandbox Sandbox mode
     */
    public function __construct($public_key, $private_key, $secret = null, $sandbox = false) {
        $this->public_key = $public_key;
        $this->private_key = $private_key;
        $this->secret = $secret;
        $this->sandbox = $sandbox;
    }
    
    /**
     * Verify a transaction
     * 
     * @param string $transactionId Transaction ID to verify
     * @return object Transaction data
     */
    public function verifyTransaction($transactionId) {
        $base_url = $this->sandbox ? Constants::SANDBOX_URL : Constants::BASE_URL;
        
        $response = wp_remote_post($base_url . '/api/v1/transactions/status', array(
            'timeout' => 30,
            'body' => array('transactionId' => $transactionId),
            'headers' => array(
                'Accept' => 'application/json',
                'Content-Type' => 'application/x-www-form-urlencoded',
                'X-API-KEY' => $this->public_key,
                'X-PRIVATE-KEY' => $this->private_key,
                'X-SECRET-KEY' => $this->secret
            )
        ));
        
        if (is_wp_error($response)) {
            give_record_gateway_error(
                __('KKiapay Gateway Error', 'kkiapay-give'),
                sprintf(__('Error verifying transaction: %s', 'kkiapay-give'), $response->get_error_message())
            );
            
            return (object) array(
                'status' => STATUS::TRANSACTION_NOT_FOUND,
                'message' => $response->get_error_message()
            );
        }
        
        $response_code = wp_remote_retrieve_response_code($response);
        
        if (200 !== $response_code) {
            give_record_gateway_error(
                __('KKiapay Gateway Error', 'kkiapay-give'),
                sprintf(__('HTTP Error %d: %s', 'kkiapay-give'), $response_code, wp_remote_retrieve_body($response))
            );
            
            return (object) array(
                'status' => STATUS::TRANSACTION_NOT_FOUND,
                'message' => sprintf(__('HTTP Error: %d', 'kkiapay-give'), $response_code)
            );
        }
        
        $response_body = wp_remote_retrieve_body($response);
        return json_decode($response_body);
    }
    
    /**
     * Verify that a transaction really paid what the site expects.
     *
     * @param string $transactionId  Transaction id sent by the browser (untrusted).
     * @param float  $expectedAmount Donation amount.
     * @param string $currency       Donation currency (kkiapay settles in XOF).
     *
     * @return string 'ok' or a failure reason.
     */
    public function checkPayment($transactionId, $expectedAmount, $currency) {
        if (!is_string($transactionId) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $transactionId)) {
            return 'invalid_transaction_id';
        }
        if ('XOF' !== strtoupper((string) $currency)) {
            return 'unsupported_currency';
        }

        $response = $this->verifyTransaction($transactionId);

        if (!is_object($response) || !isset($response->status)) {
            return 'unreachable';
        }
        if (STATUS::SUCCESS !== $response->status) {
            return 'status_' . strtolower(sanitize_key((string) $response->status));
        }
        if (isset($response->transactionId) && (string) $response->transactionId !== $transactionId) {
            return 'transaction_mismatch';
        }
        if (!isset($response->amount) || !is_numeric($response->amount)
            || round((float) $response->amount) < round((float) $expectedAmount)) {
            return 'amount_mismatch';
        }

        return 'ok';
    }

    /**
     * Atomically bind a kkiapay transaction to one donation (replay protection).
     * add_option() relies on the UNIQUE option_name index.
     *
     * @return bool false if the transaction is already used by another donation.
     */
    public static function claimTransaction($transactionId, $donationId) {
        $key = 'kkiapay_give_tx_' . md5($transactionId);
        if (add_option($key, (int) $donationId, '', false)) {
            return true;
        }

        return (int) get_option($key) === (int) $donationId;
    }
}
