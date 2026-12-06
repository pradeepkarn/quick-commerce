<?php

namespace App\Geo\Exceptions;

use RuntimeException;

/** The maps provider is not set up, or did not answer. */
class GeoUnavailable extends RuntimeException {}
