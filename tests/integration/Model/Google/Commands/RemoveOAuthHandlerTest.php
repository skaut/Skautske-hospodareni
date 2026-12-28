<?php

declare(strict_types=1);

namespace App\Model\Google\Handlers;

use App\Model\Google\Commands\RemoveOAuth;
use App\Model\Google\Entity\GoogleOAuth;
use App\Model\Google\OAuthId;
use App\Model\Payment\Group;
use CommandHandlerTest;

class RemoveOAuthHandlerTest extends CommandHandlerTest
{
    public function _before(): void
    {
        $this->tester->useConfigFiles(['Model/Google/Commands/RemoveOAuthHandlerTest.neon']);

        parent::_before();
    }

    /** @return string[] */
    public function getTestedAggregateRoots(): array
    {
        return [
            GoogleOAuth::class,
            Group::class,
        ];
    }

    public function testRemoveNonexistentOAuthSilentlyProceeds(): void
    {
        $this->commandBus->handle(new RemoveOAuth(OAuthId::generate()));
    }
}
