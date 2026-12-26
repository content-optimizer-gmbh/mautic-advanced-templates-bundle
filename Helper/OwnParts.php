<?php

declare(strict_types=1);

namespace MauticPlugin\MauticAdvancedTemplatesBundle\Helper;

use Mautic\EmailBundle\Event\EmailSendEvent;

/**
 * Keeps what a Twig block wrote for one contact out of the parts of a mail that Mautic shares between contacts.
 *
 * Mautic stores one copy of a mail per batch for the web view, and transports that send many mails in one go take one body
 * for all. For both, contacts differ in their tokens only. So a finished block becomes the value of a token. Until the very
 * end it stays in place between two marks, so that other listeners find their placeholders and links in it.
 */
class OwnParts
{
    private const ALL   = '<!--jwtwig:all-->';
    private const MARKS = '/<!--jwtwig:(\d+)-->(.*?)<!--\/jwtwig:\1-->/s';

    /** Marks every Twig block of a template that is not rendered yet. */
    public function mark(string $template): string
    {
        if (!preg_match_all(TemplateProcessor::TWIG_BLOCK, $template, $found, PREG_OFFSET_CAPTURE)) {
            return $template;
        }
        [$out, $before, $end] = ['', '', 0];
        foreach ($found[0] as $number => [$block, $start]) {
            $between = substr($template, $end, $start - $end);
            $before .= $between;
            if (!$this->isText($before)) {
                // Inside of a tag or a style sheet no mark may stand. Then the whole mail becomes one token
                return self::ALL.$template;
            }
            $out .= $between."<!--jwtwig:$number-->$block<!--/jwtwig:$number-->";
            $end = $start + strlen($block);
        }

        return $out.substr($template, $end);
    }

    public function removeMarks(string $content): string
    {
        return (string) preg_replace('/<!--\/?jwtwig:\w+-->/', '', $content);
    }

    /** Has to run after everybody else who fills placeholders or exchanges links. */
    public function moveToTokens(EmailSendEvent $event, bool $isOwnSubject, ?string $signature = null): void
    {
        $content = (string) $event->getContent();
        if (!str_contains($content, '<!--jwtwig:') && !$isOwnSubject) {
            return;
        }
        // Mautic replaces tokens one after the other, so those inside of a block have to be filled here
        $tokens = $event->getTokens();
        // Up to Mautic 6 the signature of the contact owner is set only after all listeners
        null === $signature || $tokens['{signature}'] = $signature;
        $fill   = static fn (string $text): string => str_ireplace(array_keys($tokens), array_values($tokens), $text);
        $plain  = (string) $event->getPlainText();
        $move   = static function (string $name, string $text) use ($event, $fill): string {
            $event->addToken("{twig_$name}", $fill($text));

            return "{twig_$name}";
        };

        if (str_contains($content, self::ALL)) {
            $event->setContent($move('mail', $this->removeMarks($content)));
        } elseif (str_contains($content, '<!--jwtwig:')) {
            $event->setContent($this->removeMarks((string) preg_replace_callback(self::MARKS, static fn (array $m): string => $move('block_'.$m[1], $m[2]), $content)));
        }
        if ($isOwnSubject) {
            $event->setSubject($move('subject', (string) $event->getSubject()));
        }
        $event->setPlainText($event->inTokenizationMode() ? $move('text', $plain) : $plain);
    }

    /** True where a comment may stand: neither inside of a tag nor of a style sheet, script or title. */
    private function isText(string $before): bool
    {
        $before = strtolower($before);
        foreach (['style', 'script', 'title', 'textarea'] as $tag) {
            if ((int) strrpos($before, "<$tag") > (int) strrpos($before, "</$tag")) {
                return false;
            }
        }

        return (int) strrpos($before, '<') <= (int) strrpos($before, '>');
    }
}
