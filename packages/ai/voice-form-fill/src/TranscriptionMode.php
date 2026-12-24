<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill;

enum TranscriptionMode: string
{
    case Browser = 'browser';
    case Model = 'model';
}
