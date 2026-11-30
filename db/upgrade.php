<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Changes to the plugin's table after its first version.
 *
 * @package    paygw_orboni
 * @copyright  2026 Orboni <support@orboni.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrades the plugin.
 *
 * @param int $oldversion The installed version
 * @return bool
 */
function xmldb_paygw_orboni_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026112900) {
        $table = new xmldb_table('paygw_orboni');
        $delivered = new xmldb_field('delivered', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'paymentid');
        if (!$dbman->field_exists($table, $delivered)) {
            $dbman->add_field($table, $delivered);
        }
        $paidat = new xmldb_field('paidat', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'delivered');
        if (!$dbman->field_exists($table, $paidat)) {
            $dbman->add_field($table, $paidat);
        }

        // A payment recorded by an earlier version was delivered, or the administrators
        // were told it was not. One taken but never recorded is delivered by the task.
        $DB->execute("UPDATE {paygw_orboni} SET delivered = 1 WHERE paymentid IS NOT NULL");
        $DB->execute("UPDATE {paygw_orboni} SET paidat = timemodified WHERE paidsession <> ''");

        upgrade_plugin_savepoint(true, 2026112900, 'paygw', 'orboni');
    }

    return true;
}
