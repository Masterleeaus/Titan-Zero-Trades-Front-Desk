<?php
/**
 * Monthly allowance for hosted smart-reply drafts, counted per company.
 *
 * Only a hosted draft is metered. Local templates make no hosted call and cost nothing, so they are never counted.
 * A unit is reserved before the hosted client is called. If the call produces no draft, the unit is given back, so a
 * failed or unavailable hosted call does not use up the allowance.
 *
 * Default allowance is 0: hosted drafts are off until the owner sets a figure (filter tzfd_smart_reply_monthly_allowance).
 * Tests use a fake gateway and an in-memory usage store. No live hosted service is called.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzfd-ai-hosted-client.php';

/** Atomic counter per company and month. Production keeps it in a company-scoped option; tests use memory. */
interface TZFD_AI_Smart_Reply_Usage_Store {
    /** Adds one unit when the count is below $limit. Returns true when a unit was taken. */
    public function reserve( $company, $period, $limit );

    /** Gives one unit back. Never goes below zero. */
    public function release( $company, $period );

    /** Units used in the period. */
    public function used( $company, $period );
}

final class TZFD_AI_Smart_Reply_Meter {
    const FILTER                    = 'tzfd_smart_reply_monthly_allowance';
    const DEFAULT_MONTHLY_ALLOWANCE = 0;
    const USAGE_KEY                 = 'tz_fd_smart_reply_usage';

    /** Monthly allowance of hosted drafts for one company. Never negative. */
    public static function monthly_allowance() {
        $limit = self::DEFAULT_MONTHLY_ALLOWANCE;
        if ( function_exists( 'apply_filters' ) ) {
            $limit = apply_filters( 'tzfd_smart_reply_monthly_allowance', $limit );
        }
        return max( 0, (int) $limit );
    }

    /** Current month as YYYY-MM (UTC). */
    public static function period() {
        return gmdate( 'Y-m' );
    }
}

/**
 * Hosted client wrapper that meters draft calls. Translation is passed through unchanged. Draft calls reserve one unit
 * first; with no unit left the inner client is never called and the result is allowance_exhausted.
 */
final class TZFD_AI_Metered_Draft_Client implements TZFD_AI_Hosted_Client {
    private $inner;
    private $store;
    private $company;
    private $limit;
    private $period;

    public function __construct( TZFD_AI_Hosted_Client $inner, TZFD_AI_Smart_Reply_Usage_Store $store, $company, $limit, $period ) {
        $this->inner   = $inner;
        $this->store   = $store;
        $this->company = (int) $company;
        $this->limit   = max( 0, (int) $limit );
        $this->period  = (string) $period;
    }

    public function translate( $text, $from_locale, $to_locale ) {
        return $this->inner->translate( $text, $from_locale, $to_locale );
    }

    public function draft( $purpose, array $approved_facts, $quoted_customer_text ) {
        if ( $this->company < 1 ) {
            return array( 'ok' => false, 'reason' => 'no_company' );
        }
        if ( $this->limit < 1 || ! $this->store->reserve( $this->company, $this->period, $this->limit ) ) {
            return array( 'ok' => false, 'reason' => 'allowance_exhausted' );
        }
        try {
            $result = $this->inner->draft( $purpose, $approved_facts, $quoted_customer_text );
        } catch ( Throwable $error ) {
            $this->store->release( $this->company, $this->period );
            throw $error;
        }
        // No draft was produced, so nothing was used up.
        if ( ! is_array( $result ) || empty( $result['ok'] ) ) {
            $this->store->release( $this->company, $this->period );
        }
        return is_array( $result ) ? $result : array( 'ok' => false, 'reason' => 'service_unavailable' );
    }
}
