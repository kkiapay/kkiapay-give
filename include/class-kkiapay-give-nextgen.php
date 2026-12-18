<?php
namespace KkiapayGive;

use Give\Donations\Models\Donation;
use Give\Framework\PaymentGateways\PaymentGateway;
use Give\Framework\PaymentGateways\Commands\GatewayCommand;
use Give\Framework\PaymentGateways\Commands\PaymentComplete;
use Give\Framework\PaymentGateways\Commands\PaymentRefunded;
use Give\Framework\PaymentGateways\Exceptions\PaymentGatewayException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class KkiapayGiveNextGen extends PaymentGateway {

    public static function id(): string {
        return 'kkiapay';
    }

    public function getId(): string {
        return self::id();
    }

    public function getName(): string {
        return __( 'KKiapay', 'kkiapay-give' );
    }

    public function getPaymentMethodLabel(): string {
        return __( 'kkiapay', 'kkiapay-give' );
    }

    /**
     * Required by NextGenPaymentGatewayInterface.
     * Returns the URL of the JS file that registers this gateway
     * with window.givewp.gateways.register().
     */
    public function enqueueScript( int $formId ): void {
        wp_enqueue_script(
            'kkiapay-widget',
            'https://cdn.kkiapay.me/k.js',
            [],
            KKIAPAY_GIVE_VERSION,
            true
        );

        wp_enqueue_script(
            'give-kkiapay-nextgen',
            KKIAPAY_GIVE_PLUGIN_URL . 'include/assets/js/kkiapay-nextgen.js',
            [ 'kkiapay-widget', 'wp-element' ],
            KKIAPAY_GIVE_VERSION,
            true
        );

        wp_localize_script( 'give-kkiapay-nextgen', 'give_kkiapay_nextgen_vars', array(
            'key'           => give_get_option( 'public_key_kkiapay', '' ),
            'sandbox'       => give_is_test_mode() ? 'true' : 'false',
            'position'      => give_get_option( 'position_kkiapay', 'center' ),
            'theme'         => give_get_option( 'theme_kkiapay', '' ),
            'paymentmethod' => give_get_option( 'payment_method_kkiapay', 'all' ),
        ) );
    }

    /**
     * Required by NextGenPaymentGatewayInterface.
     * Must return the URL of the enqueued JS script so GiveWP can
     * register it in the Visual Form Builder gateway list.
     */
    public function getJsHandleString(): string {
        return 'give-kkiapay-nextgen';
    }

    /**
     * Legacy form field markup (Option-based forms / GiveWP < 3 back-compat).
     */
    public function getLegacyFormFieldMarkup( int $formId, array $args ): string {
        return '';
    }

    public function createPayment( Donation $donation, $gatewayData ): GatewayCommand {
        $transactionId = isset( $gatewayData['kkiapay_transaction_id'] )
            ? $gatewayData['kkiapay_transaction_id']
            : null;

        if ( ! $transactionId ) {
            throw new PaymentGatewayException(
                __( 'Missing transaction ID.', 'kkiapay-give' )
            );
        }

        $kkiapay = new KkiapayGateway(
            give_get_option( 'public_key_kkiapay' ),
            give_get_option( 'private_key_kkiapay' ),
            give_get_option( 'secret_key_kkiapay' ),
            give_is_test_mode()
        );

        $transactionId = sanitize_text_field( (string) $transactionId );
        $result        = $kkiapay->checkPayment(
            $transactionId,
            (float) $donation->amount->formatToDecimal(),
            $donation->amount->getCurrency()->getCode()
        );

        if ( 'ok' !== $result ) {
            throw new PaymentGatewayException(
                sprintf( __( 'Payment verification failed (%s).', 'kkiapay-give' ), $result )
            );
        }

        // One kkiapay transaction can only fund one donation.
        if ( ! KkiapayGateway::claimTransaction( $transactionId, $donation->id ) ) {
            throw new PaymentGatewayException(
                __( 'This kkiapay transaction has already been used.', 'kkiapay-give' )
            );
        }

        return new PaymentComplete( $transactionId );
    }

    /**
     * Refunds are not handled by this plugin: they are managed from the kkiapay dashboard.
     */
    public function refundDonation( Donation $donation ): PaymentRefunded {
        throw new PaymentGatewayException(
            __( 'Refunds are not available from GiveWP. Please use your kkiapay dashboard.', 'kkiapay-give' )
        );
    }
}
