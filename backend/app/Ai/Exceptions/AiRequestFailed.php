<?php

namespace App\Ai\Exceptions;

use RuntimeException;

/**
 * The AI provider did not give a usable answer (timeout, error, refusal or bad JSON). The seller fills the form in.
 */
class AiRequestFailed extends RuntimeException {}
