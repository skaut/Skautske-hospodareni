<?php

declare(strict_types=1);

namespace App\Model\Payment\Fio;

use App\Model\Bank\Entity\BankAccount;
use App\Model\Bank\Exception\BankTimeLimit;
use App\Model\Bank\Exception\BankTimeout;
use App\Model\Bank\Exception\BankWrongTokenAccount;
use App\Model\Bank\Transaction;
use Cake\Chronos\ChronosDate;
use Nette\Caching\Cache;

use function array_filter;
use function array_values;
use function hash;
use function sprintf;

/**
 * FIO allows one request per 30 seconds and token, but one page may need the transactions more than once, even for
 * different periods: the overview shows the last 60 days and pairing asks for the days since the last pairing.
 * That is why the lists and failures of this request are remembered for the account and its token.
 */
class CachingClientDecorator implements IFioClient
{
    private const EXPIRATION = '5 minutes';

    /** @var array<string, list<array{since: ChronosDate, until: ChronosDate, transactions: Transaction[], isDownloaded: bool}>> */
    private array $lists = [];

    /** @var array<string, BankTimeLimit|BankTimeout|BankWrongTokenAccount> */
    private array $failures = [];

    public function __construct(private IFioClient $inner, private Cache $cache)
    {
    }

    /** @return Transaction[] */
    public function getTransactions(ChronosDate $since, ChronosDate $until, BankAccount $account): array
    {
        // The number and the token are in the key, so a changed account never gets transactions of the previous one.
        $source = sprintf('%d-%s-%s', $account->getId(), $account->getNumber(), hash('sha256', (string) $account->getToken()));

        $key = sprintf('%s-%s-%s', $source, $since->format('Y-m-d'), $until->format('Y-m-d'));

        foreach ($this->lists[$source] ?? [] as $list) {
            if (! $list['since']->lessThanOrEquals($since) || ! $list['until']->greaterThanOrEquals($until)) {
                continue;
            }

            $transactions = $this->filterByPeriod($list['transactions'], $since, $until);

            if ($list['isDownloaded']) {
                // The next request may come within the 30 seconds and ask only for this period.
                $this->cache->save($key, $transactions, [Cache::Expire => self::EXPIRATION]);
            }

            return $transactions;
        }

        // Another request would only double the waiting and end with the time limit instead of the real reason.
        if (isset($this->failures[$source])) {
            return $this->cache->load($key) ?? throw $this->failures[$source];
        }

        $isDownloaded = false;

        try {
            $transactions = $this->cache->load(
                $key,
                function (?array &$dependencies) use ($since, $until, $account, &$isDownloaded): array {
                    $dependencies[Cache::Expire] = self::EXPIRATION;
                    $isDownloaded = true;

                    return $this->inner->getTransactions($since, $until, $account);
                },
            );
        } catch (BankTimeLimit|BankTimeout|BankWrongTokenAccount $exception) {
            $this->failures[$source] = $exception;

            throw $exception;
        }

        $this->lists[$source][] = ['since' => $since, 'until' => $until, 'transactions' => $transactions, 'isDownloaded' => $isDownloaded];

        return $transactions;
    }

    /**
     * @param  Transaction[]     $transactions
     * @return list<Transaction>
     */
    private function filterByPeriod(array $transactions, ChronosDate $since, ChronosDate $until): array
    {
        return array_values(array_filter(
            $transactions,
            static function (Transaction $transaction) use ($since, $until): bool {
                $date = $transaction->getDate()->format('Y-m-d');

                return $date >= $since->format('Y-m-d') && $date <= $until->format('Y-m-d');
            },
        ));
    }
}
