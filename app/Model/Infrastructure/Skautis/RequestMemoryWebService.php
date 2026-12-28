<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Skautis;

use ArrayObject;
use LogicException;
use Skautis\Wsdl\PermissionException;
use Skautis\Wsdl\WebServiceInterface;

use function count;
use function preg_match;
use function serialize;
use function sprintf;
use function ucfirst;

/**
 * SkautIS is slow and one page often needs the same data several times. A repeated read with the same arguments is
 * answered from the memory of the current request, nothing is kept for the next one.
 *
 * Any other call may change data, so it drops everything remembered, also from the other web services: a change of
 * a person in OrganizationUnit is visible in the participants from Events. The same object is returned to every
 * caller, so answers must not be modified.
 */
final class RequestMemoryWebService implements WebServiceInterface
{
    /** @param ArrayObject<string, mixed> $answers answers shared by all web services */
    public function __construct(
        private WebServiceInterface $inner,
        private string $serviceKey,
        private ArrayObject $answers,
    ) {
    }

    /**
     * Loads several reads at once, the calls that follow are then answered from memory. It never fails: what could
     * not be loaded is asked for again by the ordinary call, which also reports the error.
     *
     * @param list<array<string, mixed>> $parameters parameters of the calls, e.g. [['ID' => 1], ['ID' => 2]]
     */
    public function preload(string $functionName, array $parameters): void
    {
        if (! $this->isRead($functionName)) {
            throw new LogicException(sprintf('Only reads can be loaded ahead, "%s" may change data.', $functionName));
        }

        $calls = [];
        foreach ($parameters as $callParameters) {
            $key = $this->createKey($functionName, [$callParameters]);

            if (! $this->answers->offsetExists($key)) {
                $calls[$key] = [$callParameters];
            }
        }

        if (count($calls) < 2 || ! $this->inner instanceof ParallelCalls) {
            return;
        }

        foreach ($this->inner->callAll($functionName, $calls) as $key => $answer) {
            $this->answers->offsetSet($key, $answer);
        }
    }

    /**
     * @param string  $functionName
     * @param mixed[] $arguments
     *
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
     */
    public function call($functionName, array $arguments = []): mixed
    {
        if (! $this->isRead($functionName)) {
            $this->answers->exchangeArray([]);

            return $this->inner->call($functionName, $arguments);
        }

        $key = $this->createKey($functionName, $arguments);

        if (! $this->answers->offsetExists($key)) {
            $this->answers->offsetSet($key, $this->inner->call($functionName, $arguments));
        }

        $answer = $this->answers->offsetGet($key);

        if ($answer instanceof PermissionException) {
            throw $answer;
        }

        return $answer;
    }

    /**
     * @param string  $functionName
     * @param mixed[] $arguments
     *
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
     */
    public function __call($functionName, $arguments): mixed
    {
        return $this->call($functionName, $arguments);
    }

    /**
     * @param string $eventName
     *
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
     */
    public function subscribe($eventName, callable $callback): void
    {
        $this->inner->subscribe($eventName, $callback);
    }

    /** SkautIS names its reads …All… and …Detail; an unknown name counts as a change, which is always safe. */
    private function isRead(string $functionName): bool
    {
        return preg_match('/All|Detail/', $functionName) === 1
            && preg_match('/Insert|Update|Delete/', $functionName) === 0;
    }

    /** @param mixed[] $arguments */
    private function createKey(string $functionName, array $arguments): string
    {
        return $this->serviceKey.'|'.ucfirst($functionName).'|'.serialize($arguments);
    }
}
