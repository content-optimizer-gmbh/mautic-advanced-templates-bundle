<?php

declare(strict_types=1);

/*
 * Two contacts, one batch: does everybody get and see only their own Twig blocks? Sends nothing.
 * MAUTIC_CONFIG_PARAMETERS='{"db_name":"poc_…","mailer_dsn":"null://null"}' php Tests/own_parts.php <mautic root>
 * Only for throwaway databases whose name starts with poc_, it writes contacts and mails.
 */

use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Helper\MailHelper;
use Mautic\EmailBundle\Model\EmailModel;

ob_start(); // Mautic 4 starts a session while it sends
$root = $argv[1] ?? exit("usage: php Tests/own_parts.php <mautic root>\n");
$_SERVER['MAUTIC_TABLE_PREFIX'] = $_ENV['MAUTIC_TABLE_PREFIX'] = '';
$web  = is_dir("$root/docroot") ? "$root/docroot" : $root;
chdir($web);
require "$root/vendor/autoload.php";
class_exists('AppKernel') || require_once "$web/app/AppKernel.php";
$kernel = new AppKernel('prod', false);
$kernel->boot();
$c  = $kernel->getContainer();
$em = $c->get('doctrine.orm.entity_manager');
$db = $em->getConnection();
str_starts_with((string) $db->fetchOne('SELECT DATABASE()'), 'poc_') || exit("refusing: not a throwaway database\n");

$failed = 0;
$same   = static function (string $what, mixed $want, mixed $got) use (&$failed): void {
    $want === $got || ++$failed;
    printf("%s  %s%s\n", $want === $got ? 'OK  ' : 'FAIL', $what, $want === $got ? '' : "\n      want ".json_encode($want, JSON_UNESCAPED_UNICODE)."\n      got  ".json_encode($got, JSON_UNESCAPED_UNICODE));
};
$now = gmdate('Y-m-d H:i:s');
foreach ([601 => 'Anna', 602 => 'Ben'] as $id => $name) {
    $db->insert('leads', ['id' => $id, 'is_published' => 1, 'points' => 0, 'firstname' => $name, 'lastname' => "L$id", 'email' => "m$id@example.org", 'date_added' => $now, 'date_identified' => $now, 'social_cache' => serialize([])]);
}
$sent = new ArrayObject();
class Keep implements Swift_Transport
{
    public $sent;
    public function isStarted() { return true; }
    public function start() {}
    public function stop() {}
    public function ping() { return true; }
    public function registerPlugin(Swift_Events_EventListener $plugin) {}
    public function send(Swift_Mime_SimpleMessage $message, &$failed = null)
    {
        $part = '';
        foreach ($message->getChildren() as $child) {
            'text/plain' === $child->getContentType() && $part = $child->getBody();
        }
        $this->sent->append(new class([$message->getSubject(), $message->getBody(), $part, key($message->getTo())]) {
            private $m;
            public function __construct(array $m) { $this->m = $m; }
            public function getSubject() { return $this->m[0]; }
            public function getHtmlBody() { return $this->m[1]; }
            public function getTextBody() { return $this->m[2]; }
            public function getTo() { return [new class($this->m[3]) { private $a; public function __construct($a) { $this->a = $a; } public function getAddress() { return $this->a; } }]; }
        });

        return 1;
    }
}
$keep = new Keep();
$keep->sent = $sent;
$swap = function () use ($keep): void { $this->transport = $keep; $this->mailer = new Swift_Mailer($keep); };
$swap->call($c->get('mautic.helper.mailer'));
$model = $c->get('mautic.email.model.email');
$rows  = static fn (): array => $db->fetchAllAssociativeIndexed('SELECT id AS k, l.* FROM leads l WHERE id IN (601, 602) ORDER BY id');
$make  = static function (string $subject, string $html) use ($model): Email {
    $email = (new Email())->setName('T')->setSubject($subject)->setCustomHtml("<html><head><title></title></head><body>$html</body></html>")->setEmailType('template');
    $email->setIsPublished(true);
    $model->saveEntity($email);

    return $email;
};
$text = static fn (string $html): string => trim((string) preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', (string) preg_replace('#<title>.*?</title>#s', '', $html)))));
/** The web view, the way Mautic's PublicController builds it */
$view = static function (Email $email) use ($db): array {
    $out = [];
    foreach ($db->fetchAllAssociative('SELECT s.lead_id, s.tokens, k.body, k.subject FROM email_stats s JOIN email_copies k ON k.id = s.copy_id WHERE s.email_id = ? ORDER BY s.lead_id', [$email->getId()]) as $row) {
        $tokens = unserialize($row['tokens']) ?: [];
        $out[]  = [str_ireplace(array_keys($tokens), $tokens, $row['subject']), str_ireplace(array_keys($tokens), $tokens, $row['body'])];
    }

    return $out;
};
$send = static function (Email $email) use ($model, $rows, $sent): array {
    $sent->exchangeArray([]);
    $model->sendEmail($email, $rows(), ['ignoreDNC' => true]);
    $all = $sent->getArrayCopy();
    usort($all, static fn ($a, $b): int => $a->getTo()[0]->getAddress() <=> $b->getTo()[0]->getAddress());

    return $all;
};
$block = static fn (string $s): string => "{% TWIG_BLOCK %}$s{% END_TWIG_BLOCK %}";

echo "== One mail each\n";
$email = $make($block('Post für {{ lead.firstname }}'), '<p>Fest</p>'.$block('<p>Hallo {{ lead.firstname }} {contactfield=lastname} <a href="https://example.org/{{ lead.firstname }}">Link</a></p>').'<p>{contactfield=lastname} '.$block('{% if lead.id > 601 %}B{% else %}A{% endif %}').'</p>');
$mails = $send($email);
$want  = ['Fest Hallo Anna L601 Link L601 A', 'Fest Hallo Ben L602 Link L602 B'];
$same('mail', $want, array_map(static fn ($m): string => $text($m->getHtmlBody()), $mails));
$same('subject', ['Post für Anna', 'Post für Ben'], array_map(static fn ($m): string => $m->getSubject(), $mails));
$same('text part', [true, true], [str_contains($mails[0]->getTextBody(), 'Hallo Anna L601'), str_contains($mails[1]->getTextBody(), 'Hallo Ben L602')]);
$same('links inside of a block are tracked', [1, 1], array_map(static fn ($m): int => preg_match_all('#href="[^"]*/r/#', $m->getHtmlBody()), $mails));
// Mautic 4 itself copies the raw subject into an empty title, for everybody the same
$same('no marks, no tokens left', 0, preg_match('/jwtwig|\{twig_|TWIG_BLOCK/', implode('', array_map(static fn ($m): string => $m->getSubject().preg_replace('#<title>.*?</title>#s', '', $m->getHtmlBody()).$m->getTextBody(), $mails))));
$same('web view', $want, array_map(static fn (array $v): string => $text($v[1]), $view($email)));
$same('subject of the web view', ['Post für Anna', 'Post für Ben'], array_column($view($email), 0));
$same('one stored copy for both', 1, (int) $db->fetchOne('SELECT COUNT(DISTINCT copy_id) FROM email_stats WHERE email_id = ?', [$email->getId()]));

echo "== Blocks where no comment may stand\n";
$email = $make('x', '<style>p { color: '.$block('{% if lead.id > 601 %}red{% else %}blue{% endif %}').' }</style><p title="'.$block('{{ lead.firstname }}').'">'.$block('{{ lead.firstname }}').'</p>');
$mails = $send($email);
$parts = static fn (string $html): string => preg_match('/color: (\w+) .*title="(\w+)">(\w+)</s', $html, $m) ? "$m[1] $m[2] $m[3]" : $html;
$same('mail', ['blue Anna Anna', 'red Ben Ben'], array_map(static fn ($m): string => $parts($m->getHtmlBody()), $mails));
$same('web view', ['blue Anna Anna', 'red Ben Ben'], array_map(static fn (array $v): string => $parts($v[1]), $view($email)));

echo "== Tokens the sender passes along, like a confirmation link\n";
$email = $make('x', $block('<p>{{ lead.firstname }} {doi_url} <a href="{doi_url}">Link</a></p>').'<p>{doi_url}</p>');
$sent->exchangeArray([]);
foreach ($rows() as $id => $row) {
    $model->sendEmail($email, $row, ['ignoreDNC' => true, 'tokens' => ['{doi_url}' => "https://example.org/confirm/$id"]]);
}
$same('own link inside and outside of a block', ['Anna https://example.org/confirm/601 Link https://example.org/confirm/601', 'Ben https://example.org/confirm/602 Link https://example.org/confirm/602'], array_map(static fn ($m): string => $text($m->getHtmlBody()), $sent->getArrayCopy()));
$same('no placeholder left', 0, preg_match('/doi_url/', implode('', array_map(static fn ($m): string => $m->getHtmlBody().$m->getTextBody(), $sent->getArrayCopy()))));

echo "== The owner of the contact as sender\n";
$db->executeStatement("UPDATE users SET signature = 'Gruss |FROM_NAME|', first_name = 'Olga', last_name = 'Owner' WHERE id = 1");
$db->executeStatement('UPDATE leads SET owner_id = 1 WHERE id = 601');
$email = $make('x', $block('<p>{{ lead.firstname }} {signature}</p>').'<p>{signature}</p>');
$email->setUseOwnerAsMailer(true);
$model->saveEntity($email);
$byOwner = array_map(static fn ($m): string => $text($m->getHtmlBody()), $send($email));
$same('signature of the owner inside and outside of a block', 'Anna Gruss Olga Owner Gruss Olga Owner', $byOwner[0]);
$same('contact without an owner: the same inside and outside', 1, preg_match('/^Ben (.*?) ?\\1$/', $byOwner[1].('Ben' === $byOwner[1] ? ' ' : '')));
$db->executeStatement('UPDATE leads SET owner_id = NULL WHERE id = 601');

echo "== Without a Twig block nothing changes\n";
$email = $make('Hallo {contactfield=firstname}', '<p>{contactfield=firstname}</p>');
$same('mail', ['Anna', 'Ben'], array_map(static fn ($m): string => $text($m->getHtmlBody()), $send($email)));
$same('no new token', 0, (int) $db->fetchOne("SELECT COUNT(*) FROM email_stats WHERE email_id = ? AND tokens LIKE '%twig_%'", [$email->getId()]));

echo "== Preview\n";
$event = new Mautic\EmailBundle\Event\EmailSendEvent(null, ['content' => '<p>'.$block('{{ lead.firstname }}').'</p>', 'subject' => 'x', 'lead' => $rows()[601]]);
$c->get('event_dispatcher')->dispatch($event, Mautic\EmailBundle\EmailEvents::EMAIL_ON_DISPLAY);
$same('finished block, no marks', '<p>Anna</p>', $event->getContent());

echo "== A transport that takes one body for all\n";
class KeepTokens extends Mautic\EmailBundle\Swiftmailer\Transport\AbstractTokenArrayTransport implements Swift_Transport
{
    public $kept = [];
    public function isStarted() { return true; }
    public function start() {}
    public function stop() {}
    public function ping() { return true; }
    public function getMaxBatchLimit() { return 100; }
    public function getBatchRecipientCount(Swift_Message $message, $toBeAdded = 1, $type = 'to') { return 1; }
    public function send(Swift_Mime_SimpleMessage $message, &$failed = null) { $this->kept[] = $message->getMetadata(); return 1; }
}
$transport = new KeepTokens();
(function () use ($transport): void { $this->transport = $transport; $this->mailer = new Swift_Mailer($transport); $this->tokenizationEnabled = true; $this->reset(); })->call($c->get('mautic.helper.mailer'));
$email = $make($block('Post für {{ lead.firstname }}'), '<p>'.$block('Hallo {{ lead.firstname }} {contactfield=lastname}').'</p>');
$model->sendEmail($email, $rows(), ['ignoreDNC' => true]);
$got = [];
foreach ($transport->kept[0] ?? [] as $to => $data) {
    $got[$to] = ($data['tokens']['{twig_subject}'] ?? '-').' / '.($data['tokens']['{twig_block_0}'] ?? '-').' / '.trim($data['tokens']['{twig_text}'] ?? '-');
}
ksort($got);
$same('everybody has their own values', ['m601@example.org' => 'Post für Anna / Hallo Anna L601 / Hallo Anna L601', 'm602@example.org' => 'Post für Ben / Hallo Ben L602 / Hallo Ben L602'], $got);

echo $failed ? "$failed failed\n" : "all passed\n";
exit($failed ? 1 : 0);
