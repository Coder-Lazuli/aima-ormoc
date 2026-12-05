<?php

namespace App\Services\Push;

use RuntimeException;

/** The push service could not be reached or refused for now (an outage, a limit, expired server credentials). */
final class PushDeliveryFailed extends RuntimeException {}
