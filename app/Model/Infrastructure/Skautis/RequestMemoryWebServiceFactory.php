<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Skautis;

use ArrayObject;
use Skautis\User;
use Skautis\Wsdl\WebServiceFactoryInterface;

/** @see RequestMemoryWebService */
final class RequestMemoryWebServiceFactory implements WebServiceFactoryInterface
{
    /** @var ArrayObject<string, mixed> */
    private ArrayObject $answers;

    public function __construct(private WebServiceFactoryInterface $inner)
    {
        $this->answers = new ArrayObject();
    }

    /**
     * @param string  $url
     * @param mixed[] $options
     *
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
     */
    public function createWebService($url, array $options): RequestMemoryWebService
    {
        return new RequestMemoryWebService(
            $this->inner->createWebService($url, $options),
            $url.'|'.($options[User::ID_LOGIN] ?? ''),
            $this->answers,
        );
    }
}
