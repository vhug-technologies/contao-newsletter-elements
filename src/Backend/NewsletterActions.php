<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\Backend;

use Contao\CoreBundle\Exception\AccessDeniedException;
use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Exception\ResponseException;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\ReadAction;
use Contao\DataContainer;
use Contao\Message;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use VHUG\NewsletterElementsBundle\Rendering\MailImageFactory;
use VHUG\NewsletterElementsBundle\Rendering\MailLinter;
use VHUG\NewsletterElementsBundle\Rendering\NewsletterRenderer;
use VHUG\NewsletterElementsBundle\ScheduledSend\DbalSendStorage;

/**
 * The "key" actions of the newsletter back end module.
 */
class NewsletterActions
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ContaoFramework $framework,
        private readonly Security $security,
        private readonly RequestStack $requestStack,
        #[Autowire(service: 'contao.csrf.token_manager')]
        private readonly CsrfTokenManagerInterface $tokenManager,
        private readonly TranslatorInterface $translator,
        private readonly NewsletterRenderer $renderer,
        private readonly MailLinter $linter,
        private readonly MailImageFactory $images,
        private readonly string $contaoCsrfTokenName,
        private readonly SendStatus $status,
    ) {
    }

    /**
     * The complete mail of an element newsletter, as HTML or with &part=text.
     */
    public function preview(DataContainer $dc): string
    {
        $newsletter = $this->getRecord($dc);

        if (!$this->renderer->hasElements((int) $newsletter['id'])) {
            $this->framework->getAdapter(Message::class)->addInfo($this->trans('nlPreviewClassic'));
            $this->back($newsletter);
        }

        $channel = $this->connection->fetchAssociative('SELECT template FROM tl_newsletter_channel WHERE id=?', [$newsletter['pid']]);
        $newsletter['template'] = $newsletter['template'] ?: ($channel['template'] ?? '');
        $this->renderer->reset();

        $request = $this->requestStack->getCurrentRequest();

        if ('text' === $request->query->get('part')) {
            // As when sending: a filled "text" field replaces the generated text
            $text = '' === trim((string) $newsletter['text']) ? $this->renderer->renderText($newsletter) : (string) $newsletter['text'];

            throw new ResponseException(new Response($text, 200, ['Content-Type' => 'text/plain; charset=UTF-8']));
        }

        $html = $this->renderer->renderHtml($newsletter);
        $info = $this->previewInfo($html, $request->getRequestUri().'&part=text');

        throw new ResponseException(new Response(preg_replace_callback('/<body[^>]*>/', static fn (array $match): string => $match[0].$info, $html, 1)));
    }

    /**
     * Resume a stopped send. Recipients in the send log are not mailed again.
     */
    public function continueSend(DataContainer $dc): void
    {
        $newsletter = $this->getRecord($dc);
        $this->checkToken();

        if (!$this->status->canContinue($newsletter)) {
            $this->info('nlNothingToDo', $newsletter);
        }

        // The mode or the recipients may have changed since the confirm dialog was built
        if ($this->status->continueHash($newsletter) !== $this->requestStack->getCurrentRequest()->query->get('confirm')) {
            $this->info('nlContinueChanged', $newsletter);
        }

        $counts = $this->status->freshCounts($newsletter);
        // The cron only takes an issue whose date has passed
        $now = time();
        $changed = $this->connection->executeStatement(
            "UPDATE tl_newsletter n SET n.sendAt=IF(n.sendState='idle' AND (n.sendAt='' OR CAST(CONCAT('0', n.sendAt) AS UNSIGNED)>?), ?, n.sendAt),
                n.sendState='sending', n.sendApproved=1, n.sendLock=0, n.sendError='', n.sendDone=?, n.sendTotal=?
                WHERE n.id=? AND (n.sendState='failed' OR (n.sendState='idle' AND n.sendTestOnly=0 AND ".DbalSendStorage::STARTED.'))',
            [$now, (string) $now, $counts['sendDone'], $counts['sendTotal'], $newsletter['id']],
        );

        $message = $newsletter['sendTestOnly'] ? 'nlContinuedTest' : 'nlContinued';
        $this->info($changed ? $message : 'nlNothingToDo', $newsletter);
    }

    /**
     * Removes the approval. An issue on which the send to the subscribers has started
     * becomes or stays "failed", so it can be continued. Everything else goes back to
     * "idle".
     */
    public function cancelSend(DataContainer $dc): void
    {
        $newsletter = $this->getRecord($dc);
        $this->checkToken();
        $test = (bool) $newsletter['sendTestOnly'];

        // Only if no send has started. Decided by the statement itself, as a running
        // send may reach the first subscriber at any moment
        $unstarted = "WHERE n.id=? AND n.sendApproved=1 AND n.sendState!='sent' AND NOT ".DbalSendStorage::STARTED;
        $changed = $test
            ? $this->connection->executeStatement("UPDATE tl_newsletter n SET n.sendApproved=0, n.sendLock=0, n.sendDone=0, n.sendTotal=0, n.sendError='', n.sendState='idle' $unstarted", [$newsletter['id']])
            : $this->connection->executeStatement(
                "UPDATE tl_newsletter n SET n.sendApproved=0, n.sendLock=0,
                    n.sendError=IF(n.sendState='failed' AND n.sendError='', ?, n.sendError),
                    n.sendState=IF(n.sendState='sending', 'idle', n.sendState) $unstarted",
                [$this->trans('nlCancelledPartly'), $newsletter['id']],
            );

        if (!$changed && $this->status->scheduledSendStarted($newsletter)) {
            $counts = $this->status->freshCounts($newsletter);
            // "idle" stays: such an issue may have been sent by hand since
            $changed = $this->connection->executeStatement(
                "UPDATE tl_newsletter SET sendApproved=0, sendLock=0,
                    sendDone=IF(sendState='idle', sendDone, ?), sendTotal=IF(sendState='idle', sendTotal, ?),
                    sendError=IF(sendState IN ('sending', 'dryrun', 'failed') AND sendError='', ?, sendError),
                    sendState=IF(sendState IN ('sending', 'dryrun'), 'failed', sendState)
                    WHERE id=? AND sendApproved=1 AND sendState!='sent'",
                [$counts['sendDone'], $counts['sendTotal'], $this->trans('nlCancelledPartly'), $newsletter['id']],
            );
        }

        $message = $test ? 'nlCancelledTest' : 'nlCancelled';
        $this->info($changed ? $message : 'nlNothingToDo', $newsletter);
    }

    /**
     * The box on top of the preview. It is not part of the mail.
     */
    private function previewInfo(string $html, string $text_url): string
    {
        $lines = [];

        foreach ($this->linter->check($html, $this->images->takeSkippedSvgs()) as [$key, $argument]) {
            $lines[] = htmlspecialchars(\sprintf($this->trans($key), $argument));
        }

        if ($lines) {
            array_unshift($lines, '<strong>'.htmlspecialchars($this->trans('nlWarnings')).'</strong>');
        }

        $lines[] = '<a href="'.htmlspecialchars($text_url).'" style="color:#000;text-decoration:underline">'.htmlspecialchars($this->trans('nlShowText')).'</a>';

        return '<div style="background:'.(\count($lines) > 1 ? '#fff3cd' : '#eee').';color:#000;padding:8px 16px;font:14px/20px sans-serif">'.implode('<br>', $lines).'</div>';
    }

    /**
     * @return array<string, mixed>
     */
    private function getRecord(DataContainer $dc): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM tl_newsletter WHERE id=?', [$dc->id]);

        if (!$row || !$this->security->isGranted(ContaoCorePermissions::DC_PREFIX.'tl_newsletter', new ReadAction('tl_newsletter', $row))) {
            throw new AccessDeniedException('Not enough permissions for newsletter ID '.$dc->id);
        }

        return $row;
    }

    private function checkToken(): void
    {
        $token = (string) $this->requestStack->getCurrentRequest()->query->get('rt');

        if (!$this->tokenManager->isTokenValid(new CsrfToken($this->contaoCsrfTokenName, $token))) {
            throw new AccessDeniedException('Invalid request token');
        }
    }

    /**
     * Show a message on the list of the channel.
     */
    private function info(string $key, array $newsletter): never
    {
        $this->framework->getAdapter(Message::class)->addInfo($this->trans($key));
        $this->back($newsletter);
    }

    private function back(array $newsletter): never
    {
        $request = $this->requestStack->getCurrentRequest();

        throw new RedirectResponseException($request->getSchemeAndHttpHost().$request->getBaseUrl().$request->getPathInfo().'?do=newsletter&table=tl_newsletter&id='.$newsletter['pid']);
    }

    private function trans(string $key): string
    {
        return $this->translator->trans('MSC.'.$key, [], 'contao_default');
    }
}
