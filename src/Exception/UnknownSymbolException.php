<?php

namespace App\Exception;

/**
 * The exchange refused a whole batch because it does not know one of its symbols.
 */
class UnknownSymbolException extends \RuntimeException
{
}
