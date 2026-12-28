<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Skautis;

use Psr\Log\LoggerInterface;
use Skautis\Wsdl\WebServiceFactoryInterface;

/** @see RetryingWebService */
final class RetryingWebServiceFactory implements WebServiceFactoryInterface
{
    private SkautisOutage $outage;

    public function __construct(private WebServiceFactoryInterface $inner, private LoggerInterface $logger)
    {
        $this->outage = new SkautisOutage();
    }

    /**
     * @param string  $url
     * @param mixed[] $options
     *
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
     */
    public function createWebService($url, array $options): RetryingWebService
    {
        return new RetryingWebService($this->inner->createWebService($url, $options), $this->outage, $this->logger);
    }
}
