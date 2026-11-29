<?php

namespace App\Services\Commercial;

use RuntimeException;

/** A rebuilt upload whose totals do not equal its stored totals: the rebuild of THAT upload is rolled back. */
class RebuildMismatch extends RuntimeException {}
