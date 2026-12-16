<?php

namespace App\SmartId;

enum AuthenticationFlow: string
{
    case DeviceLink = 'device-link';

    case Notification = 'notification';
}
