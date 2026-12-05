<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An office tried to review (approve, reject or check documents of) a business
 * outside its own town. Only the business's own town's Tourism Office reviews
 * it; the Bansud Tourism Office reviews Bansud's businesses only.
 */
class BusinessReviewScopeException extends RuntimeException {}
