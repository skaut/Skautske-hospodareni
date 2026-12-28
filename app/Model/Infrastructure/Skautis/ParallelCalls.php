<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Skautis;

use Skautis\Wsdl\PermissionException;

interface ParallelCalls
{
    /**
     * Calls one function several times at once. Only for reads: a call that failed for another reason than a missing
     * permission is left out of the result and the caller is expected to make it again in the ordinary way.
     *
     * @param array<string, mixed[]> $calls arguments of the calls
     *
     * @return array<string, mixed|PermissionException> answers by the key of the call
     */
    public function callAll(string $functionName, array $calls): array;
}
