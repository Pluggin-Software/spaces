<?php
declare(strict_types=0);

namespace estuaries_modules\Spaces;

use estuaries\Core;

/**
 * Copies Desk Reservations and Checkout's rooms into Spaces, recording every
 * row it touches in spaces_import_map so Switchover (Task 15) can roll it
 * back exactly. Only sources_present() exists yet — 1.0.0's updates.php
 * needs it to decide a fresh site's page roles (everyone signed in) from a
 * site with something to migrate (that site's own admins only, until
 * Switchover moves everyone over). Task 14 builds the real import.
 */
class Importer
{
    /**
     * Whether this site has something Spaces would import: a Desk
     * Reservations install, or Checkout's rooms (asset_checkout, the
     * booking table rooms share with vehicles). Task 14 replaces this with
     * the real check (and the real import); this is deliberately the
     * simplest thing that answers the question correctly today.
     */
    public static function sources_present(Core $core): bool
    {
        return $core->db->table_exists('DeskReservations') || $core->db->table_exists('asset_checkout');
    }
}
