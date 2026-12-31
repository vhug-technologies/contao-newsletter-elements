<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\Tests\ScheduledSend;

use Contao\Database\Result;
use VHUG\NewsletterElementsBundle\ScheduledSend\CoreNewsletterSender;

/**
 * Stands for a future core which reports a sent mail without asking the container
 * of System for the mailer.
 */
class BypassingSender extends CoreNewsletterSender
{
    protected function sendNewsletter($objEmail, Result $objNewsletter, $arrRecipient, $text, $html, ...$more): bool
    {
        return true;
    }
}
