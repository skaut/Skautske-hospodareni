<?php

declare(strict_types=1);

namespace App\Model\Payment\Fio;

use App\Model\Bank\Entity\BankAccount;
use App\Model\Bank\Exception\BankTimeLimit;
use App\Model\Bank\Exception\BankTimeout;
use App\Model\Bank\Transaction;
use Cake\Chronos\ChronosDate;
use Nette\Caching\Cache;

use function hash;
use function sprintf;

class CachingClientDecorator implements IFioClient
{
    private const EXPIRATION = '5 minutes';

    /**
     * Failures of this request. One page may need the transactions twice; asking a failing bank again would only
     * double the waiting and end with the time limit instead of the real reason.
     *
     * @var array<string, BankTimeLimit|BankTimeout>
     */
    private array $failures = [];

    public function __construct(private IFioClient $inner, private Cache $cache)
    {
    }

    /** @return Transaction[] */
    public function getTransactions(ChronosDate $since, ChronosDate $until, BankAccount $account): array
    {
        // The number and the token are in the key, so a changed account never gets transactions of the previous one.
        $key = sprintf(
            '%d-%s-%s-%s-%s',
            $account->getId(),
            $account->getNumber(),
            hash('sha256', (string) $account->getToken()),
            $since->format('Y-m-d'),
            $until->format('Y-m-d'),
        );

        if (isset($this->failures[$key])) {
            throw $this->failures[$key];
        }

        try {
            return $this->cache->load(
                $key,
                function (?array &$dependencies) use ($since, $until, $account): array {
                    $dependencies[Cache::Expire] = self::EXPIRATION;

                    return $this->inner->getTransactions($since, $until, $account);
                },
            );
        } catch (BankTimeLimit|BankTimeout $exception) {
            $this->failures[$key] = $exception;

            throw $exception;
        }
    }
}
