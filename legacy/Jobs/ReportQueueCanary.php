<?php

namespace KobaltDigital\PingPong\Jobs;

use KobaltDigital\Waakr\Jobs\ReportQueueCanary as WaakrCanary;

// Keep the serialized class name readable by workers still on the previous release.
class ReportQueueCanary extends WaakrCanary {}
