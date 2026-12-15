<?php

declare(strict_types=1);

namespace MageOS\RMA\Cron;

use MageOS\RMA\Service\AttachmentService;

/**
 * Attachments are uploaded to var/rma/tmp before the request or the comment they belong to is saved.
 * A form that is never submitted leaves its uploads there, so they are deleted after a day.
 */
class CleanTmpAttachments
{
    /**
     * @param AttachmentService $attachmentService
     */
    public function __construct(
        protected readonly AttachmentService $attachmentService
    ) {
    }

    /**
     * @return void
     */
    public function execute(): void
    {
        $this->attachmentService->cleanTmp();
    }
}
