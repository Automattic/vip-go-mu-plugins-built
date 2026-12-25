<?php
/**
 * EncodingException class.
 *
 * @package Automattic\Delta
 */

namespace Automattic\Delta;

use RuntimeException;

/**
 * Thrown when text cannot be handled the way JavaScript handles it.
 *
 * There are two cases:
 *
 * 1. The text is not valid UTF-8.
 * 2. An operation has to cut a string between the two halves of one character.
 *    JavaScript strings can hold half of such a character. PHP strings cannot,
 *    so the port stops here and never returns damaged text.
 */
class EncodingException extends RuntimeException {
}
