<?php

namespace App\Services;

use RuntimeException;

/** Its message never contains the request URL, because the bank puts the token in the URL. */
final class FioBankException extends RuntimeException {}
