<?php

namespace App\Services\Ai;

/** The provider explicitly stopped at its output limit. Contains no partial response. */
final class OutputTokenLimit extends \RuntimeException {}
