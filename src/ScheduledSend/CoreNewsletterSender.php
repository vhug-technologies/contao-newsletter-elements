<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\ScheduledSend;

use Contao\CoreBundle\ContaoCoreBundle;
use Contao\Database;
use Contao\Database\Result;
use Contao\FilesModel;
use Contao\Newsletter;
use Contao\StringUtil;
use Contao\System;

/**
 * Makes the protected send methods of core usable outside of the back end, so the
 * scheduled send produces the same mails as the manual one. The preparation is the
 * part of Newsletter::send() before the recipient loop.
 *
 * Needs a request with a session on the request stack.
 */
class CoreNewsletterSender extends Newsletter
{
    private Result $newsletter;

    private array $attachments = [];

    private string $text = '';

    private string $html = '';

    private SynchronousMailer|null $mailer = null;

    public function prepare(int $id, SynchronousMailer|null $mailer = null): void
    {
        $this->mailer = $mailer;
        $this->attachments = [];

        $newsletter = Database::getInstance()
            ->prepare('SELECT n.*, c.template AS channelTemplate, c.sender AS channelSender, c.senderName as channelSenderName, c.mailerTransport AS channelMailerTransport FROM tl_newsletter n LEFT JOIN tl_newsletter_channel c ON n.pid=c.id WHERE n.id=?')
            ->limit(1)
            ->execute($id)
        ;

        if ($newsletter->numRows < 1) {
            throw new \RuntimeException("Newsletter ID $id does not exist");
        }

        $newsletter->template = $newsletter->template ?: $newsletter->channelTemplate;
        $newsletter->sender = $newsletter->sender ?: $newsletter->channelSender;
        $newsletter->senderName = $newsletter->senderName ?: $newsletter->channelSenderName;

        if (!$newsletter->sender) {
            throw new \RuntimeException('No sender address given. Please check the newsletter channel settings.');
        }

        $container = System::getContainer();

        if ($newsletter->addFile && ($files = StringUtil::deserialize($newsletter->files, true))) {
            foreach (FilesModel::findMultipleByUuids($files) ?? [] as $file) {
                if (is_file($container->getParameter('kernel.project_dir').'/'.$file->path)) {
                    $this->attachments[] = $file->path;
                }
            }
        }

        $parser = $container->get('contao.insert_tag.parser');
        $html = (string) $newsletter->content;

        // Contao 6 sanitizes the content before sending, Contao 5 does not
        if (version_compare(ContaoCoreBundle::getVersion(), '6.0', '>=')) {
            $html = $container->get('contao.html_sanitizer')->sanitize($html);
        }

        $this->html = $this->convertRelativeUrls($parser->replaceInline($html));
        $this->text = $parser->replaceInline((string) $newsletter->text);
        $this->newsletter = $newsletter;
    }

    /**
     * @param array<string, mixed> $recipient
     *
     * @throws MailerBypassedException if Contao did not hand the mail to the direct mailer
     */
    public function sendOne(array $recipient): bool
    {
        $session = System::getContainer()->get('request_stack')->getCurrentRequest()->getSession();
        $session->set('rejected_recipients', []);

        // Core takes the mailer from System::getContainer(): Contao 5.7 and 6.0 when the
        // e-mail object is built (Contao\Email), Contao 6.1 when it is sent
        $container = System::getContainer();

        $this->mailer?->pullUsed();

        if (null !== $this->mailer) {
            System::setContainer(new MailerContainer($container, $this->mailer));
        }

        try {
            // No types here: the class of the e-mail object differs between Contao versions
            $email = $this->generateEmailObject($this->newsletter, $this->attachments);
            // False if a SendNewsletterEvent listener skips the recipient
            $handled = $this->sendNewsletter($email, $this->newsletter, $recipient, $this->text, $this->html);
        } finally {
            System::setContainer($container);
        }

        // Core catches transport errors and only remembers the address
        $rejected = $session->get('rejected_recipients', []);

        if ($handled && !$rejected && null !== $this->mailer && !$this->mailer->pullUsed()) {
            throw new MailerBypassedException((string) $recipient['email']);
        }

        return !$rejected;
    }
}
