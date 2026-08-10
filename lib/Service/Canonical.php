<?php
declare(strict_types=1);

namespace OCA\MoodleCollectivesSync\Service;

/**
 * Sender-side canonical JSON. Rules and worked examples:
 * docs/specs/02-integration/fixtures/canonical-json.md
 *
 * Receivers must NOT use this to re-encode an incoming body — they sign the raw
 * bytes as received.
 */
class Canonical {
    public function encode(mixed $value): string {
        return json_encode(
            $this->sortRecursive($value),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
                | JSON_THROW_ON_ERROR
        );
    }

    private function sortRecursive(mixed $value): mixed {
        if (is_float($value)) {
            // Contract rule 5: non-integral floats are forbidden in signed
            // payloads. PHP's textual form for them depends on the
            // serialize_precision ini setting, which differs per server — and
            // Moodle and Nextcloud run on separate servers. Byte disagreement
            // would surface only as an indistinguishable 401.
            if (is_nan($value) || is_infinite($value) || floor($value) !== $value) {
                throw new \InvalidArgumentException(
                    'non-integral float forbidden in signed payloads (canonical-json.md rule 5);'
                    . ' transmit it as a string or scaled integer'
                );
            }
        }
        if ($value instanceof \stdClass) {
            $out = (array)$value;
            ksort($out, SORT_STRING);
            return (object)array_map([$this, 'sortRecursive'], $out);
        }
        if (!is_array($value)) {
            return $value;
        }
        $isList = array_is_list($value);
        $value = array_map([$this, 'sortRecursive'], $value);
        if ($isList) {
            return $value;
        }
        ksort($value, SORT_STRING);
        return (object)$value;
    }
}
