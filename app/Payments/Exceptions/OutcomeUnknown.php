<?php

namespace App\Payments\Exceptions;

/**
 * A payment page was asked for and it is not known whether one was made:
 * no answer, a server error, an answer that was lost or could not be read,
 * a key the provider says was used for a different request or is being
 * used by another request at this moment (409), or "too many requests"
 * (429). A page MAY exist. The checkout stays "starting", everything stays held, and the
 * same request is sent again with the same key (plan section 5).
 */
final class OutcomeUnknown extends GatewayException {}
