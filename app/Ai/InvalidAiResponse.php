<?php

namespace App\Ai;

use RuntimeException;

/** The model answered, but not in the expected shape. Never carries the prompt or the answer. */
class InvalidAiResponse extends RuntimeException {}
