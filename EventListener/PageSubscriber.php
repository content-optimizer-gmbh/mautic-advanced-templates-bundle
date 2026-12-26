<?php

/*
 * @copyright   2014 Mautic Contributors. All rights reserved
 * @author      Mautic
 *
 * @link        http://mautic.org
 *
 * @license     GNU/GPLv3 http://www.gnu.org/licenses/gpl-3.0.html
 */

namespace MauticPlugin\MauticAdvancedTemplatesBundle\EventListener;

use Mautic\PageBundle\Event\PageDisplayEvent;
use Mautic\PageBundle\PageEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Mautic\LeadBundle\Tracker\ContactTracker;
use MauticPlugin\MauticAdvancedTemplatesBundle\Helper\TemplateProcessor;
use MauticPlugin\MauticAdvancedTemplatesBundle\Helper\TemplateVariables;
use Monolog\Logger;
use MauticPlugin\MauticAdvancedTemplatesBundle\Helper\FormSubmission;
use Mautic\LeadBundle\Model\LeadModel;

class PageSubscriber implements EventSubscriberInterface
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
     * @var FormSubmission
     */
    protected $formSubmissionHelper;

    /**
     * @var ContactTracker
     */
    private $contactTracker;

    /**
     * EmailSubscriber constructor.
     *
     * @param TemplateProcessor $templateProcessor
     * @param Logger $logger
     */
    public function __construct(TemplateProcessor $templateProcessor, Logger $logger, FormSubmission $formSubmissionHelper, ContactTracker $contactTracker, LeadModel $leadModel, private TemplateVariables $templateVariables)
    {
        $this->templateProcessor = $templateProcessor;
        $this->logger = $logger;
        $this->formSubmissionHelper = $formSubmissionHelper;
        $this->contactTracker       = $contactTracker;
        $this->leadModel = $leadModel;
    }    

    /**
     * {@inheritdoc}
     */
    public static function getSubscribedEvents()
    {
        return [
            PageEvents::PAGE_ON_DISPLAY   => ['onPageDisplay', 0],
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


    public function onPageDisplay(PageDisplayEvent $event)
    {

        $leadListIds = [];
	$leadLists = [];
	$leadTags = [];
        
	$content = $event->getContent();
        if (empty($content)) {
            return;
        }
        

        $formData = [];
        $lead = $this->contactTracker->getContact();        
        if($lead)
        {
            $leadCredentials = $lead->getProfileFields();
            $formData = isset($leadCredentials["id"]) ? $this->getFormData($leadCredentials["id"]) : [];
            $leadLists     = $this->leadModel->getLists($lead, true);
	    $leadTags = array_keys($lead->getTags()->toArray());
        }

        if( is_array($leadLists) )
        {
                $leadListIds   = array_keys($leadLists);
        } else {
                $leadListIds = [];
        } 

        //we want this variables in the twig engine
        $templateVars = array(
            'lead' => $lead,
            'form' => $formData,
            'tags'       => $leadTags,
            'segments'   => $leadListIds
        );
        $templateVars = $this->templateVariables->extend($templateVars, $content, $lead ? $lead->getId() : null, ['page', $event->getPage()->getId()]);

        $content = $this->templateProcessor->processTemplate($content, $templateVars);

        // Landingpage: den vom TemplateProcessor angehängten E-Mail-Tracking-Pixel wieder entfernen.
        // {tracking_pixel} wird nur in der E-Mail-Versand-Pipeline ersetzt; auf Seiten bleibt er literal
        // stehen und erzeugt einen 404 auf /%7Btracking_pixel%7D. Seiten-Tracking läuft ohnehin via mtc.js.
        $content = str_replace('<img height="1" width="1" src="{tracking_pixel}" alt="" />', '', $content);

        $event->setContent($content);
    }
}
