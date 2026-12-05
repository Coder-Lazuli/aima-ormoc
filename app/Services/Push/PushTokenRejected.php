<?php

namespace App\Services\Push;

use RuntimeException;

/** The push service no longer knows this token (the app was removed or its data cleared): the row can go. */
final class PushTokenRejected extends RuntimeException {}
