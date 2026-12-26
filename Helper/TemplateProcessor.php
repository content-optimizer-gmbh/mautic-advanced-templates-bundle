<?php

namespace MauticPlugin\MauticAdvancedTemplatesBundle\Helper;

use MauticPlugin\MauticAdvancedTemplatesBundle\Feed\FeedFactory;
use MauticPlugin\MauticCrmBundle\Integration\Salesforce\Object\Lead;
use Psr\Log\LoggerInterface;

use Twig\Environment;

class TemplateProcessor
{

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var \Twig_Environment
     */
    private $twigEnv;
    private $twigDynamicContentLoader;

    public const TWIG_BLOCK = '/{%\s?TWIG_BLOCK\s?%}(.*?){%\s?END_TWIG_BLOCK\s?%}/ism';

    /** @var  array */
    private $lead;

    /**
     * @var FeedFactory
     */
    private $feedFactory;

    /**
     * TemplateProcessor constructor.
     *
     * @param LoggerInterface            $logger
     * @param Twig_Loader_DynamicContent $twigDynamicContentLoader
     * @param FeedFactory                $feedFactory
     */
    public function __construct(LoggerInterface $logger, Twig_Loader_DynamicContent $twigDynamicContentLoader, FeedFactory $feedFactory)
    {
        $this->logger = $logger;
        $this->twigDynamicContentLoader = $twigDynamicContentLoader;
        $logger->debug('TemplateProcessor: created $twigDynamicContentLoader');

        $this->twigEnv = new \Twig\Environment(new \Twig\Loader\ChainLoader([
            $twigDynamicContentLoader, new \Twig\Loader\ArrayLoader([])
        ]));
       
        $this->configureTwig($this->twigEnv);
        $this->sandboxTwig($this->twigEnv);
        $this->feedFactory = $feedFactory;
    }


    /**
     * @param string $content
     * @param array $lead
     * @return string
     * @throws \Throwable
     */
    public function processTemplate($content, $lead)
    {
        $this->logger->debug('TemplateProcessor: Processing template');
        $content = preg_replace_callback_array([
            self::TWIG_BLOCK => $this->processTwigBlock($lead)
        ], $content);
        $this->logger->debug('TemplateProcessor: Template processed');
        
        //BUGFIX Tracking Pixel
        $trackingImg = '<img height="1" width="1" src="{tracking_pixel}" alt="" />';
        if (false === strpos($content, 'tracking_pixel')) {
          $content = str_replace('</body>', $trackingImg.'</body>', $content);
        }        
        
        return $content;
    }

    protected function configureTwig(\Twig\Environment $twig)
    {
        // You might want to register some custom TWIG tags or functions here

        // TWIG filter json_decode
        $twig->addFilter(new \Twig\TwigFilter('json_decode', function ($string) {
            return json_decode($string, true);
        }));

        $twig->addFilter(new \Twig\TwigFilter('rss', function () {
            return $this->feedFactory->getItems($this->lead['id'], func_get_args());
        }));
    }

    /**
     * Every TWIG_BLOCK runs inside of the Twig sandbox: what reaches the source, a contact value for example,
     * must not turn into PHP calls. Not allowed are constant, source, template_from_string, dump, attribute and
     * all object methods and properties. include() stays, the loader only knows the dynamic content of this Mautic
     * and that runs in the sandbox as well. If a template needs more, extend the lists, never remove the sandbox.
     */
    protected function sandboxTwig(\Twig\Environment $twig)
    {
        $tags = [
            'if', 'for', 'set', 'apply', 'spaceless', 'verbatim', 'with', 'include',
            'block', 'autoescape', 'filter', 'macro', 'import', 'from', 'do',
        ];
        $filters = [
            'abs', 'batch', 'capitalize', 'column', 'convert_encoding', 'country_name', 'currency_name',
            'currency_symbol', 'data_uri', 'date', 'date_modify', 'default', 'escape', 'e', 'filter', 'first',
            'format', 'format_currency', 'format_date', 'format_datetime', 'format_number', 'format_time',
            'html_to_markdown', 'inky_to_html', 'inline_css', 'join', 'json_encode', 'keys', 'language_name',
            'last', 'length', 'locale_name', 'lower', 'map', 'markdown_to_html', 'merge', 'nl2br', 'number_format',
            'raw', 'reduce', 'replace', 'reverse', 'round', 'slice', 'slug', 'sort', 'spaceless', 'split',
            'striptags', 'timezone_name', 'title', 'trim', 'u', 'upper', 'url_encode',
            // Filters of this plugin, see configureTwig
            'json_decode', 'rss',
        ];
        $functions = ['range', 'max', 'min', 'cycle', 'random', 'date', 'html_classes', 'country_timezones', 'include'];

        $policy = new \Twig\Sandbox\SecurityPolicy($tags, $filters, [], [], $functions);
        $twig->addExtension(new \Twig\Extension\SandboxExtension($policy, true));
    }

    private function processTwigBlock($templateVars)
    {
        $this->lead = $templateVars['lead'];
        return function ($matches) use ($templateVars) {
            $templateSource = $matches[1];
            $this->logger->debug('BLOCK SOURCE: ' . var_export($templateSource, true));
            
            try {
                $template = $this->twigEnv->createTemplate($templateSource);
                $renderedTemplate = $template->render($templateVars);

            } catch (\Twig\Sandbox\SecurityError | \Twig\Error\RuntimeError $e) {
                // Drop the block and log it, neither the construct nor the error may show up in a mail.
                // PHP function names in map, filter, sort and reduce arrive here as a RuntimeError.
                $this->logger->error('TemplateProcessor: Twig block dropped: '.$e->getMessage());
                $renderedTemplate = '';
            } catch (\Twig\Error\SyntaxError $e) {
                // $template contains one or more syntax errors
                $renderedTemplate = 'Twig Syntax Error! '.$e->getMessage();
            }
            
            $this->logger->debug('RENDERED BLOCK: ' . var_export($renderedTemplate, true));
            return $renderedTemplate;
        };
    }
}
