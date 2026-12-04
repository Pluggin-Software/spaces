<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces\Concerns;

use estuaries\Templater;
use estuaries_modules\Spaces\Spaces;

/**
 * The user guide, moved from Desk Reservations' own guide_html()/
 * absolute_url() (1.16.1) and Checkout's approver section, gaining a rooms
 * section of its own.
 *
 * The guide ships as partials under assets/templates/guide-*.twig so the
 * same words serve every audience: everyone gets the everyday sections
 * (paths, the desk page, rooms), an approver also gets the approvals part,
 * an admin gets everything. It is assembled here rather than with
 * {% include %}, which this framework's single-template ArrayLoader cannot
 * resolve.
 *
 * Consumed by estuaries\WelcomeEmail through the 'welcome' block in
 * config.php, which passes the recipient's module role names because that
 * block sets 'guide_takes_roles'.
 *
 * Part of the Spaces class, split out by topic; runs as Spaces, with
 * module_path, core and url_up_to_module belonging to the host class.
 */
trait Guide
{
    /**
     * Guide sections in reading order, and the roles that receive each.
     * 'rooms' carries no role, same as 'paths' and 'user': booking a room
     * is open to every Spaces user, not just the ones an admin assigned a
     * desk to. 'approver' goes to the named role AND an admin — an admin
     * approves too, and should be told how.
     */
    const GUIDE_SECTIONS = [
        'paths'    => [],
        'user'     => [],
        'rooms'    => [],
        'approver' => [Spaces::ROLE_APPROVER, Spaces::ROLE_ADMIN],
        'admin'    => [Spaces::ROLE_ADMIN],
    ];

    /**
     * Render the guide for the person receiving it.
     *
     * @param array $role_names this module's roles held by the recipient, as
     *                          named in user_roles. Empty renders the whole
     *                          document, which is what you want when previewing
     *                          it rather than mailing it.
     */
    public function guide_html(array $role_names = []): string
    {
        $parts = [];

        foreach (self::GUIDE_SECTIONS as $section => $roles_for_section) {
            if (empty($roles_for_section)
                || empty($role_names)
                || array_intersect($roles_for_section, $role_names)
            ) {
                $parts[] = $section;
            }
        }

        //Links in email cannot be relative. base_url carries the module marker
        //(…/spaces/m~), which the admin and rooms screens hang off; page_url
        //is the booking page as people know it, without the marker.
        $marker = $this->core->reserved_url_words['module_marker'] ?? 'm~';
        $vars = [
            'base_url' => $this->absolute_url(),
            'page_url' => preg_replace('#/' . preg_quote($marker, '#') . '/?$#', '', $this->absolute_url()),
        ];
        $html = '';

        foreach ($parts as $part) {
            if (!preg_match('/^[a-z]+$/', (string) $part)) {
                continue;
            }

            $file = $this->module_path . '/assets/templates/guide-' . $part . '.twig';

            if (is_file($file)) {
                $html .= Templater::fill_template($file, null, $vars);
            }
        }

        return $html;
    }

    /**
     * An ABSOLUTE url for one of this module's routes.
     *
     * url_up_to_module is site-RELATIVE. Fine for a link on the page, wrong for
     * anything that leaves it: in an email a relative href resolves against the
     * mail client's own document rather than the site.
     *
     * Pass the route path with its leading slash.
     */
    private function absolute_url(string $route_path = ''): string
    {
        return $this->core->full_base_web_url
             . $this->url_up_to_module
             . $route_path;
    }
}
