<?php

namespace App\Actions\People;

use RuntimeException;

/**
 * The invitation link is unknown, expired, used, cancelled, or no longer
 * backed by its inviter, or its address has an account now. Which of these
 * is never told: the page says the same for all.
 */
final class InvitationCannotBeUsed extends RuntimeException {}
