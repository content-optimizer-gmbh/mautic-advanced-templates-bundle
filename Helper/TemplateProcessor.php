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
     * Restricts email/page Twig blocks to an allowlist.
     *
     * Without a sandbox, core filters like map/filter/reduce/sort accept PHP callable
     * strings ({{ ['id']|map('system') }}) and constant() reads PHP internals, which
     * gives remote code execution to anyone allowed to edit emails. Template variables
     * are plain arrays, so no methods or properties need to be allowed.
     */
    protected function sandboxTwig(\Twig\Environment $twig)
    {
        $tags    = ['if', 'for', 'set', 'apply', 'spaceless', 'verbatim', 'with', 'include'];
        $filters = [
            'abs', 'capitalize', 'date', 'default', 'e', 'escape', 'first', 'format', 'join',
            'json_decode', 'keys', 'last', 'length', 'lower', 'nl2br', 'number_format', 'raw',
            'replace', 'round', 'rss', 'slice', 'split', 'striptags', 'title', 'trim', 'upper',
            'url_encode',
        ];
        // include() only knows the dynamic content of this Mautic, and that runs in the sandbox as well
        $functions = ['range', 'min', 'max', 'date', 'cycle', 'include'];
        // Twig >= 3.28 deprecates implicitly allowed tests (strict in 4.0); list the harmless
        // ones explicitly. "constant" stays out on purpose. Older Twig ignores the extra argument.
        $tests = ['defined', 'empty', 'null', 'none', 'even', 'odd', 'iterable', 'divisible by', 'same as'];

        $policy = new \Twig\Sandbox\SecurityPolicy($tags, $filters, [], [], $functions, $tests);
        $twig->addExtension(new \Twig\Extension\SandboxExtension($policy, true));
    }


    public static function hasTwigBlock(string $content): bool
    {
        return 1 === preg_match(self::TWIG_BLOCK, $content);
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

    private function processTwigBlock($templateVars)
    {
        $this->lead = $templateVars['lead'];
        return function ($matches) use ($templateVars) {
            $templateSource = $matches[1];
            $this->logger->debug('BLOCK SOURCE: ' . var_export($templateSource, true));

            try {
                $template = $this->twigEnv->createTemplate($templateSource);
                $renderedTemplate = $template->render($templateVars);

            } catch (\Twig\Sandbox\SecurityError|\Twig\Error\RuntimeError|\Twig\Error\LoaderError $e) {
                // Drop the block and log it, neither the construct nor the error may show up in a mail.
                // PHP function names in map, filter and sort arrive as a RuntimeError, an unknown dynamic content as a LoaderError.
                $this->logger->error('TemplateProcessor: Twig block dropped: '.$e->getMessage());
                $renderedTemplate = '';
            } catch (\Twig\Error\SyntaxError $e) {
                // $template contains one or more syntax errors
                $renderedTemplate = 'Twig Syntax Error! '.$e->getMessage();
                $renderedTemplate .= '<pre>'.print_r( $templateSource, true ).'</pre>';
            }
                    
            $this->logger->debug('RENDERED BLOCK: ' . var_export($renderedTemplate, true));
            return $renderedTemplate;
        };
    }
}
