<?php
declare(strict_types=1);

namespace estuaries_modules\Spaces\Tests;

use estuaries_modules\Spaces\Spaces;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * What a request can reach on Spaces.
 *
 * PostRouter is default-deny: nothing on this class answers until its route
 * is declared in REQUEST_METHODS (global-constraints.md, "The request
 * surface"; root CLAUDE.md, "POST handling"). Task 3 adds the first handler,
 * the Holidays screen's standard-holidays generator, and every later task
 * that adds one both adds it here and gives it its own sign-in/role check.
 *
 * Modeled on Desk Reservations' own Tests/RequestSurfaceTest.php.
 */
final class RequestSurfaceTest extends TestCase
{
    private array $saved_session = [];

    protected function setUp(): void
    {
        $this->saved_session = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->saved_session;
    }

    /** A literal list, extended by each later task that adds a handler — never built dynamically. */
    public function testTheSurfaceIsExactlyWhatThePageUses(): void
    {
        self::assertSame(
            [
                'generate_standard_holidays', 'save_settings', 'add_desk_booking', 'week_navigator', 'get_week_ajax',
                'offsite_panel', 'save_offsite', 'remove_offsite',
                'ajax_plan_upload', 'ajax_plan_save', 'ajax_plan_discard',
                'ajax_room_picks', 'submit_room_booking', 'cancel_booking',
                'ajax_approvals_table', 'approval_approve', 'approval_deny',
                'ajax_mine_table', 'widget',
                'ajax_reports_people', 'ajax_reports_days', 'ajax_reports_rooms',
                'submit_import', 'submit_switch', 'submit_rollback',
            ],
            Spaces::REQUEST_METHODS
        );
    }

    public function testEveryDeclaredMethodIsPublic(): void
    {
        foreach (Spaces::REQUEST_METHODS as $method) {
            self::assertTrue(
                (new ReflectionMethod(Spaces::class, $method))->isPublic(),
                "{$method}() is declared but not public"
            );
        }
    }

    /**
     * A new ajax_/submit_/save_/approval_/cancel_ method is either declared
     * here or it is a handler nobody can reach — the same sweep
     * tests/Unit/Security/RequestDispatchPolicyTest.php runs across the
     * whole framework, narrowed to this one class so Spaces fails its own
     * suite before the framework-wide one ever has to catch it.
     */
    public function testEveryPublicAjaxSubmitOrSaveMethodIsDeclared(): void
    {
        $undeclared = [];

        foreach ((new ReflectionClass(Spaces::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->getDeclaringClass()->getName() !== Spaces::class) {
                continue;
            }

            if (preg_match('/^(ajax_|submit_|save_|approval_|cancel_)/', $method->getName())
                && !in_array($method->getName(), Spaces::REQUEST_METHODS, true)) {
                $undeclared[] = $method->getName();
            }
        }

        self::assertSame([], $undeclared, "add each to Spaces::REQUEST_METHODS, with its own sign-in and role check");
    }

    /**
     * The methods that must never become request handlers: process() (its
     * usemethod branch, were it ever added, would call anything by name),
     * delete() (a bare id with no owner check), and the three internal
     * operations later tasks add — clear_day() (Holidays' sweep),
     * standard_holidays() (the generator's own table, called only from an
     * already-gated screen) and run_import() (Task 14's importer, never a
     * request — it is reached through the Import screen's own gated
     * handler, not by name).
     */
    public function testTheDangerousMethodsAreNotReachable(): void
    {
        foreach (['process', 'delete', 'clear_day', 'standard_holidays', 'run_import'] as $method) {
            self::assertNotContains($method, Spaces::REQUEST_METHODS, $method);
        }
    }
}
