<?php

namespace MauticPlugin\MauticAdvancedTemplatesBundle\EventListener;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Event as Events;
use Mautic\EmailBundle\Helper\PlainTextHelper;
use MauticPlugin\MauticAdvancedTemplatesBundle\Helper\TemplateProcessor;
use Monolog\Logger;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use MauticPlugin\MauticAdvancedTemplatesBundle\Helper\FormSubmission;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Entity\Lead;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Class EmailSubscriber.
 */
class EmailSubscriber implements EventSubscriberInterface
{
    /**
     * @var TemplateProcessor $templateProcessor ;
     */
    protected $templateProcessor;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var EntityManagerInterface
     */
    private $entityManager;

    /**
     * EmailSubscriber constructor.
     *
     * @param TemplateProcessor $templateProcessor
     * @param Logger $logger
     */
    public function __construct(TemplateProcessor $templateProcessor, Logger $logger, FormSubmission $formSubmissionHelper, LeadModel $leadModel, EntityManagerInterface $entityManager)
    {
        $this->templateProcessor = $templateProcessor;
        $this->logger = $logger;
        $this->formSubmissionHelper = $formSubmissionHelper;  
        $this->leadModel = $leadModel;      
        $this->entityManager = $entityManager;
    }

    /**
     * @return array
     */
    public static function getSubscribedEvents()
    {
        return [
            EmailEvents::EMAIL_ON_SEND => ['onEmailGenerate', 300],
            EmailEvents::EMAIL_ON_DISPLAY => ['onEmailGenerate', 300],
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

    /**
     * Tag names and segment ids of a contact.
     *
     * A contact entity loaded only for this lookup is detached again: during a segment
     * send the entity manager would otherwise keep every recipient (about 60 KB each)
     * until the process runs out of memory. Contacts that are already managed stay
     * untouched, because the caller may still change and flush them.
     *
     * @return array{0: string[], 1: int[]}
     */
    private function getTagsAndSegmentIds(int $leadId): array
    {
        $wasManaged = false !== $this->entityManager->getUnitOfWork()->tryGetById($leadId, Lead::class);
        $leadEntity = current($this->leadModel->getLeadsByIds([$leadId]));
        if (!$leadEntity) {
            return [[], []];
        }

        $segments = $this->leadModel->getLists($leadEntity, true);
        $result   = [
            array_keys($leadEntity->getTags()->toArray()),
            is_array($segments) ? array_keys($segments) : [],
        ];

        if (!$wasManaged) {
            $this->entityManager->detach($leadEntity);
        }

        return $result;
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
        $content = html_entity_decode($content);

        $formData = [];
        $lead = $event->getLead();
        // Previews and web views without a contact pass a lead array without "id".
        if(is_array($lead) && !empty($lead['id'])){
            $formData = $this->getFormData($lead['id']);
        }

        
        [$tags, $leadListIds] = (is_array($lead) && !empty($lead['id']))
            ? $this->getTagsAndSegmentIds((int) $lead['id'])
            : [[], []];

        //we want this variables in the twig engine
        $templateVars = array(
            'lead' => $lead,
            'form' => $formData,
            'tags'       => $tags,
            'segments'   => $leadListIds
        );        
       
        $subject = $this->templateProcessor->processTemplate($subject,  $templateVars);
        $event->setSubject($subject);

        $content = $this->templateProcessor->processTemplate($content,  $templateVars);

        $event->setContent($content, false);

        // Always generate Plaintext Version 
        $plainTextHelper = new PlainTextHelper();
        $plainTextHelper->setHtml($content);
	
        $event->setPlainText( $plainTextHelper->getText() );
    }
}
