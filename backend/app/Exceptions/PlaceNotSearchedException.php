<?php

namespace App\Exceptions;

use RuntimeException;

/** Nobody knows yet where a place is: it was not searched, or the map service gives no answer right now. */
class PlaceNotSearchedException extends RuntimeException {}
