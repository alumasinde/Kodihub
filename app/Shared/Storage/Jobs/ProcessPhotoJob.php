<?php

declare(strict_types=1);

namespace App\Shared\Storage\Jobs;

use App\Shared\Queue\Job;
use App\Shared\Queue\JobHandler;
use App\Shared\Storage\Uploads\UploadService;

/** 'photo.process': checks, cleans and re-encodes one uploaded photo. */
final class ProcessPhotoJob implements JobHandler
{
    public function __construct(private readonly UploadService $uploads)
    {
    }

    public function handle(Job $job): void
    {
        $this->uploads->process($job->string('upload'));
    }
}
