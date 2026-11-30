<?php

namespace App\Exceptions;

/**
 * An SMS could not be sent: provider failure, missing setup, or the monthly
 * budget is used up. Verification must stop; nothing falls back to email.
 */
class SmsUnavailableException extends \RuntimeException {}
