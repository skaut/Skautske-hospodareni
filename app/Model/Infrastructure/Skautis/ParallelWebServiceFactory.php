<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Skautis;

use Psr\Log\LoggerInterface;
use Skautis\Wsdl\WebServiceFactoryInterface;

/** @see ParallelWebService */
final class ParallelWebServiceFactory implements WebServiceFactoryInterface
{
    public function __construct(private SoapRequestPool $requests, private LoggerInterface $logger)
    {
    }

    /**
     * @param string               $url
     * @param array<string, mixed> $options
     *
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
     */
    public function createWebService($url, array $options): ParallelWebService
    {
        return new ParallelWebService($url, $options, $this->requests, $this->logger);
    }
}
