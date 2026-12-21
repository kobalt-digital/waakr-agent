<?php

namespace KobaltDigital\Waakr;

use Composer\InstalledVersions;

class AgentVersion
{
    public function current(): string
    {
        $package = InstalledVersions::isInstalled('kobaltdigital/waakr-agent')
            ? 'kobaltdigital/waakr-agent'
            : 'kobaltdigital/pingpong-agent';

        return InstalledVersions::getPrettyVersion($package) ?? 'unknown';
    }
}
