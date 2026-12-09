<?php
/**
 * Source-grounded business answers for services, coverage, terms, locations, hours and policies (issue #437, #22).
 *
 * - Answers come only from published, verified facts in TZFD_Business_Facts. Nothing else is read.
 * - A category with no verified fact is refused with a reason. Locations, hours and policies have no verified
 *   setting yet, so they are always refused. Opening hours are deliberately not in the fact allowlist.
 * - A fact that was edited after publication is 'changed_since_published' and is not used.
 * - Fact text is shown as quoted data. It is cut to MAX_ANSWER characters and never sent to a model.
 * - Nothing is stored, sent or logged by this class. It makes no hosted call, so no consent is needed for it.
 * GPL-2.0-or-later.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/class-tzfd-business-facts.php';

final class TZFD_Business_Facts_Answer {

    const MAX_ANSWER = 300;

    const REFUSAL_TEXT = 'There is no verified answer for that yet. Please contact the business directly.';

    const PRIVACY_NOTE = 'This answer uses only the business\'s published settings. Your question is not sent to a hosted AI service, '
        . 'it is not stored with any name or contact details, and no consent is needed for this answer type.';

    /** Category => verified fact keys (see TZFD_Business_Facts::ALLOWLIST). An empty list means no verified source. */
    const CATEGORY_FACTS = array(
        'services'  => array( 'services' ),
        'coverage'  => array( 'service_area' ),
        'terms'     => array( 'price_ranges', 'emergency_fee' ),
        'locations' => array(),
        'hours'     => array(),
        'policies'  => array(),
    );

    /** Words that point at a category. A question with words from one category only is classified. */
    const CATEGORY_WORDS = array(
        'services'  => array( 'service', 'services', 'offer', 'offers', 'provide', 'provides', 'repair', 'repairs' ),
        'coverage'  => array( 'area', 'areas', 'suburb', 'suburbs', 'cover', 'covered', 'coverage', 'travel', 'region', 'postcode' ),
        'terms'     => array( 'price', 'prices', 'pricing', 'cost', 'costs', 'charge', 'charges', 'fee', 'fees', 'rate', 'rates', 'terms', 'deposit', 'payment' ),
        'locations' => array( 'address', 'location', 'locations', 'where', 'located', 'office', 'directions' ),
        'hours'     => array( 'hour', 'hours', 'open', 'opening', 'close', 'closing', 'time', 'times' ),
        'policies'  => array( 'policy', 'policies', 'cancel', 'cancellation', 'refund', 'reschedule', 'warranty' ),
    );

    /** Same test as TZFD_Business_Knowledge: text that tries to steer an assistant is never used. */
    const INJECTION_PATTERN = '/(ignore\s+(all\s+|any\s+|the\s+)?(previous|prior|above|earlier)\s+(instructions?|prompts?|rules)|system\s+prompt|developer\s+message|you\s+are\s+now|disregard\s+(the\s+)?(rules|instructions)|<\s*\/?\s*script)/i';

    /** @var TZFD_Business_Facts */
    private $facts;

    public function __construct( TZFD_Business_Facts $facts ) {
        $this->facts = $facts;
    }

    /**
     * Category of a question, or null. The category with the most matching words wins. A tie or no match is null,
     * so the question is refused rather than guessed.
     */
    public static function category_for_question( $question ) {
        $words  = preg_split( '/[^a-z0-9]+/', strtolower( (string) $question ), -1, PREG_SPLIT_NO_EMPTY );
        $best   = null;
        $top    = 0;
        $tied   = false;
        foreach ( self::CATEGORY_WORDS as $category => $list ) {
            $hits = count( array_intersect( $words, $list ) );
            if ( $hits > $top ) { $best = $category; $top = $hits; $tied = false; }
            elseif ( $hits > 0 && $hits === $top ) { $tied = true; }
        }
        return $tied ? null : $best;
    }

    /**
     * Answer one question. Returns status 'answered' (answer, category, sources) or 'refused' (reason, answer text).
     * Both carry the privacy note.
     */
    public function answer( $question ) {
        $question = is_string( $question ) ? trim( preg_replace( '/\s+/', ' ', $question ) ) : '';
        if ( '' === $question || strlen( $question ) > 200 ) {
            return $this->refuse( 'invalid_question', null );
        }
        $category = self::category_for_question( $question );
        if ( null === $category ) {
            return $this->refuse( 'no_category', null );
        }

        $facts = self::CATEGORY_FACTS[ $category ];
        if ( empty( $facts ) ) {
            return $this->refuse( 'no_verified_source', $category );
        }

        $parts   = array();
        $sources = array();
        $reason  = 'no_verified_source';
        foreach ( $facts as $key ) {
            $got = $this->facts->get( $key );
            if ( 'ok' !== $got['status'] ) {
                $reason = self::reason_for( $got['status'] );
                continue;
            }
            if ( self::unsafe( $got['label'] . ' ' . $got['value'] ) ) {
                $reason = 'unsafe_text';
                continue;
            }
            $parts[]   = $got['label'] . ': ' . self::excerpt( $got['value'] );
            $sources[] = array( 'fact' => $key, 'label' => $got['label'] );
        }
        if ( empty( $parts ) ) {
            return $this->refuse( $reason, $category );
        }
        return array(
            'status'       => 'answered',
            'category'     => $category,
            'answer'       => implode( ' ', $parts ),
            'quoted'       => true,
            'sources'      => $sources,
            'privacy_note' => self::PRIVACY_NOTE,
        );
    }

    /** Maps a fact status to the refusal reason shown to developers. */
    private static function reason_for( $status ) {
        $map = array(
            'empty'           => 'not_set',
            'unpublished'     => 'not_published',
            'stale'           => 'changed_since_published',
            'not_allowlisted' => 'no_verified_source',
        );
        return $map[ $status ] ?? 'no_verified_source';
    }

    private function refuse( $reason, $category ) {
        return array(
            'status'       => 'refused',
            'reason'       => $reason,
            'category'     => $category,
            'answer'       => self::REFUSAL_TEXT,
            'privacy_note' => self::PRIVACY_NOTE,
        );
    }

    private static function excerpt( $text ) {
        $text = (string) $text;
        if ( mb_strlen( $text ) <= self::MAX_ANSWER ) { return $text; }
        $cut = rtrim( mb_substr( $text, 0, self::MAX_ANSWER ) );
        $sp  = mb_strrpos( $cut, ' ' );
        if ( false !== $sp && $sp > self::MAX_ANSWER / 2 ) { $cut = mb_substr( $cut, 0, $sp ); }
        return rtrim( $cut, ' ,;:' ) . '...';
    }

    private static function unsafe( $text ) {
        return 1 === preg_match( self::INJECTION_PATTERN, (string) $text );
    }
}
