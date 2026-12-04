<?php

namespace App\Services\Ai;

use RuntimeException;

/** A provider error, worded for the admin (never contains the API key). */
final class AiException extends RuntimeException {}
