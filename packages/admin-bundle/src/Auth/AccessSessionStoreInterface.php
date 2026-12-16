<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Auth;

/**
 * Lets an access token be refused once the session that issued it has ended.
 *
 * An access token is stateless: until it expires, nothing checks it against
 * anything, so signing out or killing a session only stopped the *next* token
 * from being issued — the one already in a stolen cookie kept working for up to
 * `access_token_ttl`. Each access token now names its session (the `sid` claim,
 * which is the refresh token's `jti`), and a store that implements this
 * interface is asked whether that session is still alive.
 *
 * It is separate from {@see RefreshTokenStoreInterface} so a store written
 * before this existed keeps working: one that does not implement it is simply
 * not asked, and its access tokens stay valid until they expire, as before.
 */
interface AccessSessionStoreInterface
{
    /**
     * Whether the session — the refresh token with this `jti` — is neither
     * revoked nor expired.
     *
     * Called on every authenticated request, so it has to be one indexed read.
     */
    public function isSessionActive(string $sessionId): bool;
}
