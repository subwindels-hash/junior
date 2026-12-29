<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * ProviderKey — a vendor secret exactly as it must go on the wire.
 *
 * A provider key is typed or copy-pasted by a human, and the paste is rarely
 * the bare token: vendor dashboards show the *header*
 * (`Authorization: Token eyJ…`), the docs show `Bearer …`, and a copied line
 * often arrives wrapped, quoted or with a trailing newline. Every one of those
 * was previously sent verbatim, so the vendor answered "Invalid API secret
 * key" about a key that was in fact correct — and the operator was told to
 * re-check the one thing that was not wrong.
 *
 * A real vendor key never contains whitespace, quotes or an auth prefix, so
 * stripping those is lossless for a real key and repairs the paste.
 *
 * A class, not a helper function, because adapters are plain libraries: a
 * helper is autoloaded during a request but not when an adapter is built from
 * a test or a CLI script, and a normaliser that silently does nothing is the
 * bug it exists to prevent.
 */
class ProviderKey {

    /**
     * @param mixed $raw stored plaintext (possibly a JSON credential blob)
     * @return string the bare secret, or '' when there is none
     */
    public static function normalise($raw) {
        $value = is_scalar($raw) ? (string)$raw : '';
        $trimmed = trim($value);

        // Some providers store a JSON blob (VTpass, Dojah, Reloadly, Prestmit)
        // even where a raw key is expected: take the secret out of it.
        if ($trimmed !== '' && $trimmed[0] === '{') {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                foreach (array('api_key', 'secret_key', 'api_secret', 'client_secret', 'token', 'secret', 'key') as $field) {
                    if (isset($decoded[$field]) && is_scalar($decoded[$field])
                            && trim((string)$decoded[$field]) !== '') {
                        $value = (string)$decoded[$field];
                        break;
                    }
                }
            }
        }

        // "Authorization: Token abc", "token=abc", "Bearer abc", "API-KEY: abc".
        $value = preg_replace('/^\s*authorization\s*[:=]\s*/i', '', trim($value));
        $value = preg_replace('/^(token|bearer|api[_-]?key|secret)\s*[:=]\s*/i', '', trim($value));
        $value = preg_replace('/^(token|bearer)\s+/i', '', trim($value));
        $value = trim($value, " \t\r\n\"'`<>");
        // A wrapped or double-spaced paste would corrupt the header.
        $value = preg_replace('/\s+/', '', $value);

        return (string)$value;
    }

    /**
     * The key a provider row stores, or null when there is nothing usable.
     * Fail-closed: a row that cannot be decrypted yields null, never ciphertext.
     */
    public static function from_row($ci, $provider) {
        if (!isset($ci->encryptionservice)) $ci->load->library('EncryptionService');
        $raw = $ci->encryptionservice->open(isset($provider->api_key_encrypted) ? $provider->api_key_encrypted : null);
        if ($raw === null) return null;
        $key = self::normalise($raw);
        return $key === '' ? null : $key;
    }
}
