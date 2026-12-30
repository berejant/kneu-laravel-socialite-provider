<?php

namespace SocialiteProviders\Kneu;

use SocialiteProviders\Manager\SocialiteWasCalled;

class KneuExtendSocialite
{
    /**
     * Register the provider.
     */
    public function handle(SocialiteWasCalled $socialiteWasCalled): void
    {
        $socialiteWasCalled->extendSocialite('kneu', Provider::class);
    }
}
