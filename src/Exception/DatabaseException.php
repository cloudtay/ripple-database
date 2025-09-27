<?php declare(strict_types=1);
/**
 * Copyright © 2024 cclilshy
 * Email: jingnigg@gmail.com
 *
 * This software is licensed under the MIT License.
 * For full license details, please visit: https://opensource.org/licenses/MIT
 *
 * By using this software, you agree to the terms of the license.
 * Contributions, suggestions, and feedback are always welcome!
 */

namespace Ripple\Database\Exception;

use Ripple\Database\MySQL\Exception\SqlStateMessage;
use RuntimeException;
use Throwable;

class DatabaseException extends RuntimeException
{
    /**
     * @param string $sqlState
     * @param string $message
     * @param int $code
     * @param Throwable|null $previous
     */
    public function __construct(
        string $sqlState,
        string $message = "",
        int $code = 0,
        ?Throwable $previous = null
    ) {
        $desc = SqlStateMessage::describe($sqlState);
        parent::__construct("SQLSTATE[{$sqlState}]: {$desc}: {$code} {$message}", $code, $previous);
    }
}
