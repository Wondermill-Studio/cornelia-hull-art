import { createHmac } from 'node:crypto';

/**
 * Codes for an authenticator-app key (RFC 6238: HMAC-SHA1, 30-second steps,
 * 6 digits), as Google Authenticator computes them, so browser tests can
 * answer the two-factor challenge. The keys are the browser-testing
 * instance's throw-away ones (fixtures/accounts.json, or a person made by
 * the people fixture). tests/Feature/Security/TwoFactorRequiredTest.php
 * checks the server agrees on the RFC's test vector; so does
 * `totp('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 59_000)` here: '287082'.
 */

const STEP_SECONDS = 30;
const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function base32Decode(key: string): Buffer {
    const clean = key.replace(/=+$/, '').replace(/\s+/g, '').toUpperCase();
    let bits = 0;
    let value = 0;
    const bytes: number[] = [];

    for (const character of clean) {
        const index = ALPHABET.indexOf(character);

        if (index === -1) {
            throw new Error('Not a base32 key.');
        }

        value = (value << 5) | index;
        bits += 5;

        if (bits >= 8) {
            bytes.push((value >>> (bits - 8)) & 0xff);
            bits -= 8;
        }
    }

    return Buffer.from(bytes);
}

/** The 30-second step a moment falls in. */
export function stepAt(milliseconds: number = Date.now()): number {
    return Math.floor(milliseconds / 1000 / STEP_SECONDS);
}

/** Milliseconds until the next step begins. */
export function untilNextStep(milliseconds: number = Date.now()): number {
    return (stepAt(milliseconds) + 1) * STEP_SECONDS * 1000 - milliseconds;
}

/** The code the app would show at that moment. */
export function totp(key: string, milliseconds: number = Date.now()): string {
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(stepAt(milliseconds)));

    const hmac = createHmac('sha1', base32Decode(key)).update(counter).digest();
    const offset = hmac[hmac.length - 1] & 0x0f;
    const binary =
        ((hmac[offset] & 0x7f) << 24) |
        (hmac[offset + 1] << 16) |
        (hmac[offset + 2] << 8) |
        hmac[offset + 3];

    return String(binary % 1_000_000).padStart(6, '0');
}
