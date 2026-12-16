<?php

namespace App\SmartId;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

final class QrCodeRenderer
{
    public function toDataUri(string $content): string
    {
        $options = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'outputBase64' => true,
            'eccLevel' => EccLevel::L,
            'addQuietzone' => true,
            'quietzoneSize' => 4,
            'connectPaths' => true,
            'drawLightModules' => false,
        ]);

        return (new QRCode($options))->render($content);
    }
}
