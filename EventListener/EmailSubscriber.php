<?php

namespace MauticPlugin\MauticAdvancedTemplatesBundle\EventListener;
use Mautic\CoreBundle\Helper\EmojiHelper;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Event as Events;
use Mautic\EmailBundle\Helper\PlainTextHelper;
use MauticPlugin\MauticAdvancedTemplatesBundle\Helper\OwnParts;
use MauticPlugin\MauticAdvancedTemplatesBundle\Helper\TemplateProcessor;
use Monolog\Logger;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use MauticPlugin\MauticAdvancedTemplatesBundle\Helper\FormSubmission;
use Mautic\LeadBundle\Model\LeadModel;

/**
 * Class EmailSubscriber.
 */
class EmailSubscriber implements EventSubscriberInterface
{
    /** After everybody else, the links are exchanged at -9999 */
    private const LAST = -20000;

    /** @var OwnParts */
    private $ownParts;

    /** @var LeadModel */
    private $leadModel;

    /** @var bool */
    private $isOwnSubject = false;

    /**
     * @var TemplateProcessor $templateProcessor ;
     */
    protected $templateProcessor;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * EmailSubscriber constructor.
     *
     * @param TemplateProcessor $templateProcessor
     * @param Logger $logger
     */
    public function __construct(TemplateProcessor $templateProcessor, Logger $logger, FormSubmission $formSubmissionHelper, LeadModel $leadModel, OwnParts $ownParts)
    {
        $this->templateProcessor = $templateProcessor;
        $this->logger = $logger;
        $this->formSubmissionHelper = $formSubmissionHelper;
        $this->leadModel = $leadModel;
        $this->ownParts = $ownParts;
    }

    /**
     * @return array
     */
    public static function getSubscribedEvents()
    {
        return [
            EmailEvents::EMAIL_ON_SEND => [['onEmailGenerate', 300], ['onEmailGenerated', self::LAST]],
            EmailEvents::EMAIL_ON_DISPLAY => [['onEmailGenerate', 300], ['onEmailDisplayed', self::LAST]],
        ];
    }

    /**
     * Try to retrieve the current form values of the active lead 
     * 
     * @param integer $leadId  
     * @param integer $emailId
     */
    private function getFormData($leadId)
    {
        return $this->formSubmissionHelper->getFormData($leadId);
    }

    public function onEmailGenerated(Events\EmailSendEvent $event): void
    {
        if (!$event->isDynamicContentParsing()) {
            $this->ownParts->moveToTokens($event, $this->isOwnSubject, $this->getOwnerSignature($event));
        }
    }

    public function onEmailDisplayed(Events\EmailSendEvent $event): void
    {
        $content = (string) $event->getContent();
        if ($content !== $clean = $this->ownParts->removeMarks($content)) {
            $event->setContent($clean);
        }
    }

    /** The way MailHelper builds it. Null leaves the default signature. */
    private function getOwnerSignature(Events\EmailSendEvent $event): ?string
    {
        $lead  = $event->getLead();
        $email = $event->getEmail();
        if (!$email || !$email->getUseOwnerAsMailer() || !is_array($lead) || empty($lead['owner_id'])) {
            return null;
        }
        $owner = $this->leadModel->getRepository()->getLeadOwner($lead['owner_id']);
        if (empty($owner['signature'])) {
            return null;
        }
        $signature = str_replace('|FROM_NAME|', $owner['first_name'].' '.$owner['last_name'], nl2br($owner['signature']));

        return EmojiHelper::toHtml($signature);
    }

    /**
     * Search and replace tokens with content
     *
     * @param Events\EmailSendEvent $event
     * @throws \Throwable
     * @throws \Twig_Error_Loader
     * @throws \Twig_Error_Syntax
     */
    public function onEmailGenerate(Events\EmailSendEvent $event)
    {
        if ($event->isDynamicContentParsing()) {
            // prevent a loop
            return;
        }

        $this->logger->info('onEmailGenerate MauticAdvancedTemplatesBundle\EmailSubscriber');

        if ($event->getEmail()) {
            $subject = $event->getEmail()->getSubject();
            $content = $event->getEmail()->getCustomHtml();
        }else{
            $subject = $event->getSubject();
            $content = $event->getContent();
        }

        $formData = [];
        $lead = $event->getLead();
        if(is_array($lead)){
            $formData = $this->getFormData($lead['id']);
        }

        //we want this variables in the twig engine
        $templateVars = array(
            'lead' => $lead,
            'form' => $formData
        );        
       
        $this->isOwnSubject = 1 === preg_match(TemplateProcessor::TWIG_BLOCK, (string) $subject);
        $subject = $this->templateProcessor->processTemplate($subject,  $templateVars);
        $event->setSubject($subject);

        $content = $this->templateProcessor->processTemplate($this->ownParts->mark((string) $content),  $templateVars);
        $event->setContent($content, false);

        // Always generate Plaintext Version 
        $event->setPlainText( (new PlainTextHelper($this->ownParts->removeMarks($content)))->getText() );
    }
}
