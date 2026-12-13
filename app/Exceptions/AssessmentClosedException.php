<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a student tries to change an assessment that is already finished
 * or whose time (including the submission grace period) has run out.
 */
class AssessmentClosedException extends RuntimeException
{
}
