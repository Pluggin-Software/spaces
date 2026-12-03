<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries\Templater;
use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;
use Twig\Loader\ArrayLoader;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Node;
use Twig\Source;

/**
 * Every Spaces template, held to the same rules
 * tests/Unit/Core/AutoescapeEverywhereTest.php holds core's own to (root
 * CLAUDE.md, "Rendering pipeline"):
 *
 *   - no |e followed by anything but |raw or |nl2br (an |e Twig's own
 *     autoescape then wraps again escapes twice);
 *   - no {% include %} (Templater::fill_template() builds a single-template
 *     ArrayLoader, so an include has nothing to resolve against and throws);
 *   - a <form method="post"> carries {{ csrf_field }}.
 *
 * Runs over no templates today — Spaces has none yet — and still asserts,
 * so the first template a later task adds is checked from the start rather
 * than from whenever somebody remembers to extend this test.
 */
final class TemplatesTest extends TestCase
{
    public function testEveryTemplateObeysTheRenderingRules(): void
    {
        $env      = Templater::environment(new ArrayLoader([]), 'html');
        $problems = [];

        foreach (glob(Paths::module('Spaces') . '/assets/templates/*.twig') ?: [] as $path) {
            $name = basename($path);
            $code = (string) file_get_contents($path);

            if (preg_match('/\{%-?\s*include\b/', $code)) {
                $problems[] = "{$name}: {% include %} does not work here — render the partial in PHP and print its HTML";
            }

            if (preg_match('/<form\b[^>]*\bmethod\s*=\s*["\']post["\']/i', $code) && !str_contains($code, 'csrf_field')) {
                $problems[] = "{$name}: a method=\"post\" form carries no csrf_field";
            }

            $module = $env->parse($env->tokenize(new Source($code, $name)));
            foreach (self::double_escapes($module) as $line) {
                $problems[] = "{$name}:{$line}: an |e inside an expression autoescape wraps again — drop the inner |e";
            }
        }

        self::assertSame([], $problems);
    }

    /**
     * Copied from tests/Unit/Core/AutoescapeEverywhereTest.php's own helper
     * (root CLAUDE.md says to reuse it; it is private there, so it travels
     * here by copy rather than by reference).
     */
    private static function double_escapes(Node $node): array
    {
        $lines = [];
        if (self::is_auto_escape($node) && self::holds_written_escape($node->getNode('node'))) {
            $lines[] = $node->getTemplateLine();
        }
        foreach ($node as $child) {
            $lines = array_merge($lines, self::double_escapes($child));
        }

        return $lines;
    }

    /** The escape Twig adds itself: escape(strategy, charset, true). */
    private static function is_auto_escape(Node $node): bool
    {
        if (!$node instanceof FilterExpression || self::filter_name($node) !== 'escape') {
            return false;
        }
        $args = iterator_to_array($node->getNode('arguments'));
        $last = end($args);

        return count($args) === 3 && $last instanceof ConstantExpression && $last->getAttribute('value') === true;
    }

    private static function holds_written_escape(Node $node): bool
    {
        if ($node instanceof FilterExpression && in_array(self::filter_name($node), ['e', 'escape'], true) && !self::is_auto_escape($node)) {
            $args     = iterator_to_array($node->getNode('arguments'));
            $strategy = $args ? reset($args) : null;
            if (!($strategy instanceof ConstantExpression && in_array($strategy->getAttribute('value'), ['url', 'js'], true))) {
                return true;
            }
        }
        foreach ($node as $child) {
            if (self::holds_written_escape($child)) {
                return true;
            }
        }

        return false;
    }

    private static function filter_name(FilterExpression $node): string
    {
        return (string) ($node->hasAttribute('name') ? $node->getAttribute('name') : $node->getNode('filter')->getAttribute('value'));
    }
}
