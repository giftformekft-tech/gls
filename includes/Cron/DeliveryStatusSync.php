<?php
/**
 * Delivery Status Sync (Cron)
 * 6 óránként lekérdezi a GLS / Express One API-t és ha a csomag kézbesítve,
 * átállítja a WooCommerce rendelés státuszát "teljesítve"-re, ha pedig
 * a feladóhoz visszakerült, "visszaküldve"-re.
 */

namespace MyGLS\Cron;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class DeliveryStatusSync {

    /** Végállapotok; a label tábla status mezőjébe is ezek kerülnek. */
    private const DELIVERED = 'delivered';
    private const RETURNED  = 'returned';

    // GLS státuszkódok (MyGLS API, Appendix G)
    private const GLS_DELIVERED_CODES = [ 5, 58, 92 ]; // 58 = szomszédnak átadva
    private const GLS_RETURNED_CODES  = [ 23, 40 ];    // visszaküldve a feladónak

    // Express One küldemény állapotok (get_parcel_history, "state")
    private const EONE_STATE_RETURNING = 1;            // élővissza: még úton van visszafelé
    private const EONE_STATES_RETURNED = [ 2, 3 ];     // véglegvissza
    private const EONE_STATE_DELIVERED = 4;

    public function __construct() {
        add_action( 'mygls_sync_delivery_statuses', [ $this, 'run' ] );
    }

    /**
     * Fő futtatási logika – ezt hívja meg a WP cron hook.
     */
    public function run() {
        mygls_log( 'DeliveryStatusSync: futás kezdete', 'info' );

        global $wpdb;

        // Csak "Szállítás alatt" státuszú rendelések
        $orders = wc_get_orders( [
            'status'  => [ 'wc-szallitas-alatt', 'szallitas-alatt' ],
            'limit'   => -1,
            'return'  => 'ids',
        ] );

        if ( empty( $orders ) ) {
            mygls_log( 'DeliveryStatusSync: nincs "Szállítás alatt" rendelés', 'info' );
            return;
        }

        mygls_log( 'DeliveryStatusSync: ' . count( $orders ) . ' rendelés vizsgálata', 'info' );

        // API kliensek – csak egyszer példányosítjuk
        $gls_client  = null;
        $eone_client = null;

        foreach ( $orders as $order_id ) {
            // Label rekord a saját táblánkból
            $label = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}mygls_labels WHERE order_id = %d ORDER BY created_at DESC LIMIT 1",
                $order_id
            ) );

            if ( ! $label ) {
                mygls_log( "DeliveryStatusSync: #{$order_id} rendeléshez nincs label rekord, kihagyjuk", 'debug' );
                continue;
            }

            // Már rögzített végállapot → kihagyjuk
            if ( in_array( $label->status, [ self::DELIVERED, self::RETURNED ], true ) ) {
                continue;
            }

            $parcel_number = $label->parcel_number;
            $carrier       = $label->carrier;

            mygls_log( "DeliveryStatusSync: #{$order_id} – carrier={$carrier}, parcel={$parcel_number}", 'debug' );

            if ( $carrier === 'expressone' ) {
                $outcome = $this->check_expressone( $parcel_number, $eone_client );
            } else {
                // GLS (alapértelmezett)
                $outcome = $this->check_gls( $parcel_number, $gls_client );
            }

            if ( $outcome !== null ) {
                $this->close_order( $order_id, $label->id, $carrier, $parcel_number, $outcome );
            }
        }

        mygls_log( 'DeliveryStatusSync: futás vége', 'info' );
    }

    // -------------------------------------------------------------------------
    // GLS státusz ellenőrzés
    // -------------------------------------------------------------------------

    /**
     * @param string          $parcel_number
     * @param \MyGLS\API\Client|null $client  (referencia – csak egyszer példányosítjuk)
     * @return string|null  self::DELIVERED, self::RETURNED, vagy null ha még úton van
     */
    private function check_gls( $parcel_number, &$client ) {
        if ( $client === null ) {
            if ( ! function_exists( 'mygls_get_api_client' ) ) {
                return null;
            }
            $client = mygls_get_api_client();
        }

        if ( ! $client ) {
            return null;
        }

        $result = $client->getParcelStatuses( $parcel_number );

        if ( isset( $result['error'] ) ) {
            mygls_log( "DeliveryStatusSync GLS hiba ({$parcel_number}): " . $result['error'], 'error' );
            return null;
        }

        // Debug: nyers API válasz naplózása
        mygls_log( "DeliveryStatusSync GLS nyers válasz ({$parcel_number}): " . wp_json_encode( $result ), 'debug' );

        // A GLS API válasza {"d": {"ParcelStatusList": [...]}} formátumú
        $data        = $result['d'] ?? $result;
        $status_list = $data['ParcelStatusList'] ?? [];

        mygls_log( "DeliveryStatusSync GLS státuszok ({$parcel_number}): " . wp_json_encode( $status_list ), 'debug' );

        $codes = [];
        foreach ( $status_list as $status ) {
            $codes[] = (int) ( $status['StatusCode'] ?? 0 );
        }

        // A visszaküldés az erősebb: ilyenkor a "kézbesítve" kód a feladónak
        // való visszaadást (vagy a visszaküldés előtti átadást) jelentheti.
        if ( array_intersect( $codes, self::GLS_RETURNED_CODES ) ) {
            mygls_log( "DeliveryStatusSync GLS visszaküldve: {$parcel_number}", 'info' );
            return self::RETURNED;
        }

        if ( array_intersect( $codes, self::GLS_DELIVERED_CODES ) ) {
            mygls_log( "DeliveryStatusSync GLS kézbesítve: {$parcel_number}", 'info' );
            return self::DELIVERED;
        }

        return null;
    }

    // -------------------------------------------------------------------------
    // Express One státusz ellenőrzés
    // -------------------------------------------------------------------------

    /**
     * @param string                      $parcel_number
     * @param \ExpressOne\API\Client|null $client  (referencia)
     * @return string|null  self::DELIVERED, self::RETURNED, vagy null ha még úton van
     */
    private function check_expressone( $parcel_number, &$client ) {
        if ( $client === null ) {
            if ( ! class_exists( 'ExpressOne\\API\\Client' ) ) {
                return null;
            }
            $client = new \ExpressOne\API\Client();
        }

        // --- 1. próba: get_parcel_history ---
        // Ez megy előre, mert csak ennek a "state" mezője különbözteti meg
        // a visszaküldött csomagot a címzettnek kézbesítettől.
        $result   = $client->getParcelHistory( $parcel_number );
        $response = isset( $result['error'] ) ? [] : ( $result['response'] ?? [] );

        if ( ! empty( $response ) ) {
            $state = (int) ( $response['state'] ?? -1 );

            if ( in_array( $state, self::EONE_STATES_RETURNED, true ) ) {
                mygls_log( "DeliveryStatusSync EOne visszaküldve (state={$state}): {$parcel_number}", 'info' );
                return self::RETURNED;
            }

            if ( $state === self::EONE_STATE_RETURNING ) {
                return null;
            }

            if ( $state === self::EONE_STATE_DELIVERED ) {
                mygls_log( "DeliveryStatusSync EOne kézbesítve (state={$state}): {$parcel_number}", 'info' );
                return self::DELIVERED;
            }

            // Alternatíva: az esemény-listából is megállapítható
            foreach ( $response['history'] ?? [] as $event ) {
                if ( $this->is_expressone_delivery_event( $event ) ) {
                    mygls_log( "DeliveryStatusSync EOne kézbesítve (history event): {$parcel_number}", 'info' );
                    return self::DELIVERED;
                }
            }
        }

        // --- 2. próba: get_parcel_status (utolsó esemény) ---
        $result = $client->getParcelStatus( $parcel_number );

        if ( ! isset( $result['error'] ) && $this->is_expressone_delivery_event( $result['response'] ?? [] ) ) {
            mygls_log( "DeliveryStatusSync EOne kézbesítve (status): {$parcel_number}", 'info' );
            return self::DELIVERED;
        }

        return null;
    }

    /**
     * DEL / DLV = kézbesítve, POD = Proof of Delivery
     */
    private function is_expressone_delivery_event( $event ) {
        $code = strtoupper( $event['event_code'] ?? '' );
        $name = mb_strtolower( $event['event_name'] ?? '', 'UTF-8' );

        return in_array( $code, [ 'DEL', 'DLV', 'POD' ], true ) || strpos( $name, 'sikeres kézbesítés' ) !== false;
    }

    // -------------------------------------------------------------------------
    // Rendelés lezárása
    // -------------------------------------------------------------------------

    /**
     * Rendelés átállítása a csomag végállapota szerint, label rekord frissítése.
     *
     * @param string $outcome  self::DELIVERED vagy self::RETURNED
     */
    private function close_order( $order_id, $label_db_id, $carrier, $parcel_number, $outcome ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        // Csak ha még nem teljesítve (elkerüljük a dupla átállítást)
        if ( $order->get_status() === 'completed' ) {
            return;
        }

        if ( $outcome === self::RETURNED ) {
            $new_status = 'visszakuldve';
            /* translators: 1: carrier, 2: parcel number */
            $note = __( '%1$s csomag visszakerült a feladóhoz. Csomagszám: %2$s', 'mygls-woocommerce' );
        } else {
            $new_status = 'completed';
            /* translators: 1: carrier, 2: parcel number */
            $note = __( '%1$s csomag kézbesítve – automatikusan teljesítve. Csomagszám: %2$s', 'mygls-woocommerce' );
        }

        $order->update_status( $new_status, sprintf( $note, strtoupper( $carrier ), $parcel_number ) );

        mygls_log( "DeliveryStatusSync: #{$order_id} rendelés → {$new_status} ({$carrier} / {$parcel_number})", 'info' );

        // Label tábla frissítése
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'mygls_labels',
            [ 'status' => $outcome ],
            [ 'id'     => $label_db_id ],
            [ '%s' ],
            [ '%d' ]
        );
    }
}
