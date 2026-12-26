<?php

declare(strict_types=1);

/*
 * What may a Twig block do, and does a contact value stay text? Sends nothing.
 * MAUTIC_CONFIG_PARAMETERS='{"db_name":"poc_…"}' php Tests/sandbox.php <mautic root>
 * Only for throwaway databases whose name starts with poc_, it writes one dynamic content.
 */

use Mautic\DynamicContentBundle\DynamicContentEvents;
use Mautic\DynamicContentBundle\Entity\DynamicContent;
use Mautic\CoreBundle\Event\TokenReplacementEvent;
use Mautic\LeadBundle\Entity\Lead;

ob_start();
$root = $argv[1] ?? exit("usage: php Tests/sandbox.php <mautic root>\n");
$_SERVER['MAUTIC_TABLE_PREFIX'] = $_ENV['MAUTIC_TABLE_PREFIX'] = '';
chdir($root);
require "$root/vendor/autoload.php";
class_exists('AppKernel') || require_once "$root/app/AppKernel.php";
$kernel = new AppKernel('prod', false);
$kernel->boot();
$c  = $kernel->getContainer();
$em = $c->get('doctrine.orm.entity_manager');
str_starts_with((string) $em->getConnection()->fetchOne('SELECT DATABASE()'), 'poc_') || exit("refusing: not a throwaway database\n");

$failed = 0;
$same   = static function (string $what, string $want, string $got) use (&$failed): void {
    $want === $got || ++$failed;
    printf("%s  %s%s\n", $want === $got ? 'OK  ' : 'FAIL', $what, $want === $got ? '' : "\n      want ".json_encode($want)."\n      got  ".json_encode($got));
};
$dwc = (new DynamicContent())->setName('sandbox-item')->setContent('[{{ lead.firstname }}]');
$em->persist($dwc);
$bad = (new DynamicContent())->setName('sandbox-bad')->setContent('{{ constant("PHP_VERSION") }}');
$em->persist($bad);
$em->flush();

$processor = $c->get('mautic.plugin.advanced_templates.helper.template_processor');
$run       = static fn (string $twig): string => $processor->processTemplate("{% TWIG_BLOCK %}$twig{% END_TWIG_BLOCK %}", ['lead' => ['id' => 1, 'firstname' => 'Anna', 'cart' => '[{"n":"A","p":2},{"n":"B","p":1}]'], 'form' => []]);

$same('value', 'Anna', $run('{{ lead.firstname }}'));
$same('loop over JSON', 'A2B1', $run('{% set c = lead.cart|json_decode %}{% for i in c %}{{ i.n }}{{ i.p }}{% endfor %}'));
$same('condition and filters', 'ANNA', $run('{% if lead.firstname|length > 2 %}{{ lead.firstname|upper }}{% endif %}'));
$same('arrow function', '2', $run('{{ lead.cart|json_decode|filter(i => i.p > 1)|map(i => i.p)|join }}'));
$same('include() of a dynamic content', '[Anna]', $run("{{ include('dc:sandbox-item') }}"));
$same('include tag', '[Anna]', $run("{% include 'dc:sandbox-item' %}"));
$same('an included content is sandboxed too', '', $run("{{ include('dc:sandbox-bad') }}"));
$same('constant()', '', $run('{{ constant("PHP_VERSION") }}'));
$same('source()', '', $run("{{ source('dc:sandbox-item') }}"));
foreach (['map' => "{{ ['echo HACKED']|map('system')|join }}", 'filter' => "{{ ['echo HACKED']|filter('system')|join }}", 'sort' => "{{ ['echo HACKED','1']|sort('system')|join }}", 'reduce' => "{{ [1]|reduce('system','echo HACKED') }}"] as $name => $twig) {
    ob_start();
    $out = $run($twig).ob_get_clean();
    $same("PHP function through $name", 'no', false === strpos(str_replace('echo HACKED', '', $out), 'HACKED') ? 'no' : 'yes');
}

$lead = new Lead();
$lead->setId(1);
$lead->setFields(['core' => ['firstname' => ['alias' => 'firstname', 'type' => 'text', 'value' => '{% TWIG_BLOCK %}{{ 7*6 }}{% END_TWIG_BLOCK %}']]]);
$event = new TokenReplacementEvent('Hi {contactfield=firstname} {% TWIG_BLOCK %}{{ 1+1 }}{% END_TWIG_BLOCK %}', $lead, []);
$c->get('event_dispatcher')->dispatch(DynamicContentEvents::TOKEN_REPLACEMENT, $event);
$same('dynamic content: own block runs, the contact value stays text', 'yes', false === strpos($event->getContent(), '42') && false !== strpos($event->getContent(), ' 2') && false !== strpos($event->getContent(), '7*6') ? 'yes' : 'no: '.$event->getContent());

echo $failed ? "$failed failed\n" : "all passed\n";
exit($failed ? 1 : 0);
