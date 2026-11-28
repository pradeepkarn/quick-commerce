<?php

namespace App\Catalog\Support;

use RuntimeException;

/**
 * A video could not be processed. The message is shown to the seller, so it says what to do, not what ffmpeg said.
 */
class VideoProcessingException extends RuntimeException {}
