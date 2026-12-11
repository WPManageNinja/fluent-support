<?php
/**
 * An account whose email nobody has checked gets no customer portal.
 *
 * WooCommerce (My Account, checkout, Store API) and many other forms log the
 * registrant in during the same request with no inbox check. So a new account
 * is marked unverified (user meta _fluent_email_unverified, shared by the
 * Fluent plugins) and the portal stays closed until it proves the inbox. Proof
 * removes the mark and adopts the unlinked customer records on the email
 * (Patchstack report against 2.5.1).
 *
 * The suite runs under WP-CLI, which the code trusts as proof, so a filter on
 * fluent_support/registration_email_verified turns the 'cli' source off to
 * stand in for a web registration.
 */

use FluentSupport\App\Hooks\Handlers\CustomerPortalHandler;
use FluentSupport\App\Hooks\Handlers\ExternalPages;
use FluentSupport\App\Models\Attachment;
use FluentSupport\App\Models\Customer;
use FluentSupport\App\Models\Ticket;
use FluentSupport\App\Modules\Customers\CustomerService;
use FluentSupport\App\Modules\PermissionManager;
use FluentSupport\App\Services\EmailClaimService;

return function () {

    $marker  = FsFactory::marker();
    $adminId = get_current_user_id();
    $userIds = [];

    $becomeUser = function ($userId) {
        wp_set_current_user($userId);
        PermissionManager::currentUserPermissions(false);
    };

    $register = function ($slug, $email) use ($marker, &$userIds) {
        $userId = wp_insert_user([
            'user_login' => substr($marker . '-' . $slug, 0, 60),
            'user_email' => $email,
            'user_pass'  => wp_generate_password(20),
            'role'       => 'subscriber',
        ]);

        if (is_wp_error($userId)) {
            throw new RuntimeException('Could not create WP user: ' . $userId->get_error_message());
        }

        $userIds[] = (int) $userId;

        return (int) $userId;
    };

    // A web registration: nobody signed in, and WP-CLI does not count.
    $webRegistration = function ($proven, $user, $source) {
        return $source === 'cli' ? false : $proven;
    };

    $unlinkedWithTicket = function ($email) {
        $customer = FsFactory::customer(['email' => $email, 'user_id' => null]);
        $ticket   = FsFactory::ticket(['customer_id' => $customer->id, 'privacy' => 'private']);

        return [$customer, $ticket];
    };

    // The portal's ticket list as the signed-in user: the HTTP status.
    $portalStatus = function () {
        return (int) FsTest::rest('GET', '/customer-portal/tickets', ['per_page' => 20])['status'];
    };

    // The ticket ids the signed-in user's portal lists.
    $portalTicketIds = function () {
        $list = FsTest::rest('GET', '/customer-portal/tickets', ['per_page' => 100, 'filter_type' => 'all']);
        FsTest::assertHealthy($list, 'GET /customer-portal/tickets');
        $rows = json_decode(wp_json_encode($list['data']['tickets']), true);

        return array_map('intval', array_column((array) ($rows['data'] ?? []), 'id'));
    };

    add_filter('fluent_support/registration_email_verified', $webRegistration, 10, 3);

    try {
        FsTest::case('a_web_registration_is_unverified_and_links_nothing', function () use (
            $becomeUser, $register, $unlinkedWithTicket, $marker
        ) {
            $email = $marker . '-reg-victim@example.invalid';
            list($victim) = $unlinkedWithTicket($email);

            $becomeUser(0);
            $attackerId = $register('reg-attacker', $email);

            FsTest::assert(EmailClaimService::isUnverified($attackerId), 'a web registration must be marked unverified');
            FsTest::assertSame($email, (string) get_user_meta($attackerId, '_fluent_email_unverified', true),
                'the shared meta must hold the unverified address');
            FsTest::assert(empty(Customer::find($victim->id)->user_id),
                'registering with a customer email must not link that customer to the account');
        });

        FsTest::case('an_unverified_account_gets_no_portal_data', function () use (
            $becomeUser, $register, $unlinkedWithTicket, $marker, $portalStatus
        ) {
            // The account registered first; mail from the address arrives later.
            $email = $marker . '-reg-first@example.invalid';
            $becomeUser(0);
            $attackerId = $register('reg-first', $email);
            $piped = CustomerService::findOrCreate(['email' => $email, 'first_name' => 'Real']);
            FsFactory::adoptRestCustomer($piped);
            FsFactory::ticket(['customer_id' => $piped->id, 'privacy' => 'private']);

            $becomeUser($attackerId);
            FsTest::assert($portalStatus() >= 400, 'customer portal routes must refuse an unverified account');

            $html = (new CustomerPortalHandler())->renderPortal();
            FsTest::assert(strpos($html, 'fs_email_verify_screen') !== false, 'the portal page must show the verify screen');
            FsTest::assert(strpos($html, 'fluent_support_client_app') === false, 'the portal app must not load');
        });

        FsTest::case('a_new_customer_is_not_linked_to_an_unverified_account_with_its_email', function () use (
            $becomeUser, $register, $marker, $adminId
        ) {
            // A subscriber sets their account email to an address with no customer
            // yet; the address's owner then writes in (form, agent, piping, MCP).
            $becomeUser($adminId);
            $attackerId = $register('link-attacker', $marker . '-link-attacker@example.invalid');
            $email = $marker . '-link-victim@example.invalid';
            $becomeUser($attackerId);
            wp_update_user(['ID' => $attackerId, 'user_email' => $email]);
            FsTest::assert(EmailClaimService::isUnverified($attackerId), 'precondition: the self-service change is unverified');

            $becomeUser($adminId);
            $victim = FsFactory::adoptRestCustomer(CustomerService::findOrCreate(['email' => $email, 'first_name' => 'Victim']));
            FsTest::assert(empty(Customer::find($victim->id)->user_id),
                'the new customer must not be linked to an account whose email is unverified');

            $searched = $marker . '-link-search@example.invalid';
            $becomeUser($attackerId);
            wp_update_user(['ID' => $attackerId, 'user_email' => $searched]);
            $becomeUser($adminId);
            $imported = Customer::where('email', $searched)->first();
            FsTest::assert(!$imported, 'precondition: no customer holds the searched address');
            // The customer search imports the WordPress user with the address (Pro only).
            if (defined('FLUENT_SUPPORT_PRO_DIR_FILE')) {
                CustomerService::importByEmail($searched);
                $imported = Customer::where('email', $searched)->first();
                if ($imported) {
                    FsFactory::adoptRestCustomer($imported);
                }
                FsTest::assert(!$imported, 'the customer search must not import an unverified account');
            }
        });

        FsTest::case('an_unverified_account_writing_in_as_itself_is_a_guest', function () use (
            $becomeUser, $register, $marker, $adminId
        ) {
            // The account writes in first (a form while signed in passes its user_id),
            // so its record would hold the address and catch the owner's tickets.
            $becomeUser($adminId);
            $attackerId = $register('self-attacker', $marker . '-self-attacker@example.invalid');
            $email = $marker . '-self-victim@example.invalid';
            $becomeUser($attackerId);
            wp_update_user(['ID' => $attackerId, 'user_email' => $email]);
            FsTest::assert(EmailClaimService::isUnverified($attackerId), 'precondition: the self-service change is unverified');

            $first = FsFactory::adoptRestCustomer(CustomerService::findOrCreate(['user_id' => $attackerId, 'email' => $email]));
            FsTest::assert(empty(Customer::find($first->id)->user_id), 'an unverified account must not be linked to its own new record');

            $becomeUser($adminId);
            $victim = CustomerService::findOrCreate(['email' => $email]);
            FsTest::assertSame((int) $first->id, (int) $victim->id, 'the owner writes into the same unlinked record');
            FsTest::assert(!Customer::where('user_id', $attackerId)->where('email', $email)->exists(),
                'no record may tie the account to the unproven address');
        });

        FsTest::case('an_unverified_account_never_writes_into_another_accounts_record', function () use (
            $becomeUser, $register, $marker, $adminId, $portalTicketIds
        ) {
            // A customer moves their account to a new address; their record keeps the
            // old one until they prove the new one.
            $becomeUser($adminId);
            $oldEmail = $marker . '-moved-old@example.invalid';
            $formerId = $register('moved-former', $oldEmail);
            $former = FsFactory::adoptRestCustomer(CustomerService::findOrCreate(['user_id' => $formerId, 'email' => $oldEmail]));
            $newEmail = $marker . '-moved-new@example.invalid';
            $becomeUser($formerId);
            wp_update_user(['ID' => $formerId, 'user_email' => $newEmail]);

            // A new account registers the freed address, unproven, and writes in signed in.
            $becomeUser(0);
            $newcomerId = $register('moved-newcomer', $oldEmail);
            FsTest::assert(EmailClaimService::isUnverified($newcomerId), 'precondition: a web registration is unverified');
            $becomeUser($newcomerId);
            $written = CustomerService::findOrCreate(['user_id' => $newcomerId, 'email' => $oldEmail]);
            if ((int) $written->id !== (int) $former->id) {
                FsFactory::adoptRestCustomer($written);
            }
            $ticket = FsFactory::ticket(['customer_id' => $written->id]);
            FsTest::assert((int) $written->id !== (int) $former->id, "the ticket must not go on the other account's record");
            FsTest::assert(empty(Customer::find($written->id)->user_id), 'the new record stays unlinked until the inbox is proven');

            $becomeUser($formerId);
            FsTest::assertSame('confirmed', EmailClaimService::confirmInboxProof($formerId, $newEmail), 'the former account proves its new address');
            FsTest::assert(!in_array((int) $ticket->id, $portalTicketIds(), true), "the former account must not see the new account's ticket");

            $becomeUser($newcomerId);
            FsTest::assertSame('confirmed', EmailClaimService::confirmInboxProof($newcomerId, $oldEmail), 'the new account proves its address');
            FsTest::assert(in_array((int) $ticket->id, $portalTicketIds(), true), 'the new account sees its own ticket');
        });

        FsTest::case('a_blocked_account_stays_blocked_after_changing_its_email', function () use (
            $becomeUser, $register, $marker, $adminId
        ) {
            $becomeUser($adminId);
            $oldEmail = $marker . '-blocked-old@example.invalid';
            $userId = $register('blocked', $oldEmail);
            $own = FsFactory::adoptRestCustomer(CustomerService::findOrCreate(['user_id' => $userId, 'email' => $oldEmail]));
            Customer::where('id', $own->id)->update(['status' => 'inactive']);

            $email = $marker . '-blocked-new@example.invalid';
            $becomeUser($userId);
            wp_update_user(['ID' => $userId, 'user_email' => $email]);
            FsTest::assert(EmailClaimService::isUnverified($userId), 'precondition: the self-service change is unverified');

            $found = CustomerService::findOrCreate(['user_id' => $userId, 'email' => $email]);
            if ((int) $found->id !== (int) $own->id) {
                FsFactory::adoptRestCustomer($found);
            }
            FsTest::assertSame((int) $own->id, (int) $found->id, 'the blocked record must answer for the account');
        });

        FsTest::case('a_block_on_any_linked_record_survives_an_email_change', function () use (
            $becomeUser, $register, $marker, $adminId
        ) {
            // The oldest linked record is active; a newer one is blocked.
            $becomeUser($adminId);
            $oldEmail = $marker . '-blocked2-old@example.invalid';
            $userId = $register('blocked2', $oldEmail);
            FsFactory::customer(['email' => $oldEmail, 'user_id' => $userId]);
            $blocked = FsFactory::customer(['email' => $marker . '-blocked2-other@example.invalid', 'user_id' => $userId, 'status' => 'inactive']);

            $email = $marker . '-blocked2-new@example.invalid';
            $becomeUser($userId);
            wp_update_user(['ID' => $userId, 'user_email' => $email]);

            $found = CustomerService::findOrCreate(['user_id' => $userId, 'email' => $email]);
            if ((int) $found->user_id !== $userId) {
                FsFactory::adoptRestCustomer($found);
            }
            FsTest::assert($found->isBlocked(), 'a blocked record must keep the account blocked');
            FsTest::assertSame((int) $blocked->id, (int) $found->id, 'the blocked record must answer for the account');
            $becomeUser($adminId);
        });

        FsTest::case('an_administrator_correcting_an_unverified_email_verifies_it', function () use (
            $becomeUser, $register, $marker, $adminId
        ) {
            $becomeUser($adminId);
            $userId = $register('admin-fix', $marker . '-admin-fix-old@example.invalid');
            $becomeUser($userId);
            wp_update_user(['ID' => $userId, 'user_email' => $marker . '-admin-fix-typo@example.invalid']);
            FsTest::assert(EmailClaimService::isUnverified($userId), 'precondition: the self-service change is unverified');

            $becomeUser($adminId);
            $email = $marker . '-admin-fix-new@example.invalid';
            wp_update_user(['ID' => $userId, 'user_email' => $email]);
            FsTest::assert(!EmailClaimService::isUnverified($userId), "an administrator's change must clear the mark");
            $owner = EmailClaimService::ownerOfEmail($email);
            FsTest::assertSame($userId, $owner ? (int) $owner->ID : 0, 'the corrected address links to the account');
        });

        FsTest::case('an_account_adding_its_first_email_is_unverified', function () use (
            $becomeUser, $register, $marker, $adminId
        ) {
            $becomeUser($adminId);
            $userId = $register('first-email', $marker . '-first-email-old@example.invalid');
            global $wpdb;
            $wpdb->update($wpdb->users, ['user_email' => ''], ['ID' => $userId]);
            clean_user_cache($userId);

            $becomeUser($userId);
            wp_update_user(['ID' => $userId, 'user_email' => $marker . '-first-email@example.invalid']);
            FsTest::assert(EmailClaimService::isUnverified($userId), 'a first email nobody checked must be unverified');
        });

        FsTest::case('an_agent_added_customer_is_not_linked_to_an_unverified_account', function () use (
            $becomeUser, $register, $marker, $adminId
        ) {
            $becomeUser($adminId);
            $attackerId = $register('add-attacker', $marker . '-add-attacker@example.invalid');
            $email = $marker . '-add-victim@example.invalid';
            $becomeUser($attackerId);
            wp_update_user(['ID' => $attackerId, 'user_email' => $email]);
            FsTest::assert(EmailClaimService::isUnverified($attackerId), 'precondition: the self-service change is unverified');

            $becomeUser($adminId);
            $res = FsTest::rest('POST', '/customers', ['email' => $email, 'first_name' => 'Victim']);
            FsTest::assertSame(200, (int) $res['status'], 'the agent adds the customer');
            $added = FsFactory::adoptRestCustomer(Customer::where('email', $email)->first());
            FsTest::assert(empty($added->user_id), 'Add customer must not link an account whose email is unverified');
        });

        FsTest::case('proving_the_inbox_links_the_records_made_while_unverified', function () use (
            $becomeUser, $register, $marker, $adminId, $portalStatus, $portalTicketIds
        ) {
            // The real owner sets their new address themselves, then mail and a
            // signed-in form arrive before they prove it.
            $becomeUser($adminId);
            $ownerId = $register('prove-new', $marker . '-prove-new-old@example.invalid');
            $email = $marker . '-prove-new@example.invalid';
            $becomeUser($ownerId);
            wp_update_user(['ID' => $ownerId, 'user_email' => $email]);
            FsTest::assert(EmailClaimService::isUnverified($ownerId), 'precondition: the self-service change is unverified');

            $becomeUser($adminId);
            $mailed = FsFactory::adoptRestCustomer(CustomerService::findOrCreate(['email' => $email]));
            $mailedTicket = FsFactory::ticket(['customer_id' => $mailed->id]);
            $becomeUser($ownerId);
            $formed = CustomerService::findOrCreate(['user_id' => $ownerId, 'email' => $email]);
            FsTest::assertSame((int) $mailed->id, (int) $formed->id, 'the signed-in form must use the same record');
            $formTicket = FsFactory::ticket(['customer_id' => $formed->id]);

            FsTest::assert(empty(Customer::find($mailed->id)->user_id), 'before proof the record must stay unlinked');
            FsTest::assert($portalStatus() >= 400, 'before proof the portal must stay closed');

            FsTest::assertSame('confirmed', EmailClaimService::confirmInboxProof($ownerId, $email), 'the inbox proof must confirm');

            FsTest::assertSame($ownerId, (int) Customer::find($mailed->id)->user_id, 'after proof the record must be linked');
            FsTest::assert(!EmailClaimService::isUnverified($ownerId), 'after proof the account must be verified');
            $ids = $portalTicketIds();
            FsTest::assert(in_array((int) $mailedTicket->id, $ids, true), 'the portal must list the mailed ticket');
            FsTest::assert(in_array((int) $formTicket->id, $ids, true), 'the portal must list the form ticket');
        });

        FsTest::case('proving_the_inbox_moves_an_older_record_and_folds_in_the_new_one', function () use (
            $becomeUser, $register, $marker, $adminId, $portalTicketIds
        ) {
            // The account already has a record on its old address.
            $becomeUser($adminId);
            $oldEmail = $marker . '-prove-move-old@example.invalid';
            $ownerId = $register('prove-move', $oldEmail);
            $own = FsFactory::adoptRestCustomer(CustomerService::findOrCreate(['user_id' => $ownerId, 'email' => $oldEmail]));
            FsTest::assertSame($ownerId, (int) $own->user_id, 'precondition: the account has its own record');
            $oldTicket = FsFactory::ticket(['customer_id' => $own->id]);

            $email = $marker . '-prove-move-new@example.invalid';
            $becomeUser($ownerId);
            wp_update_user(['ID' => $ownerId, 'user_email' => $email]);
            FsTest::assert(EmailClaimService::isUnverified($ownerId), 'precondition: the self-service change is unverified');

            $becomeUser($adminId);
            $stray = FsFactory::adoptRestCustomer(CustomerService::findOrCreate(['email' => $email]));
            FsTest::assert((int) $stray->id !== (int) $own->id && empty($stray->user_id), 'before proof the new address gets its own unlinked record');
            $newTicket = FsFactory::ticket(['customer_id' => $stray->id]);
            FsTest::assertSame($oldEmail, (string) Customer::find($own->id)->email, 'before proof the own record keeps its old address');

            $becomeUser($ownerId);
            FsTest::assertSame('confirmed', EmailClaimService::confirmInboxProof($ownerId, $email), 'the inbox proof must confirm');

            $moved = Customer::find($own->id);
            FsTest::assertSame($email, (string) $moved->email, 'the own record must move to the proven address');
            FsTest::assertSame($ownerId, (int) $moved->user_id, 'the own record stays linked');
            FsTest::assertSame((int) $own->id, (int) Ticket::find($newTicket->id)->customer_id, 'the new ticket must move to the own record');
            FsTest::assert(!Customer::find($stray->id), 'the emptied stray record must be removed');
            $ids = $portalTicketIds();
            FsTest::assert(in_array((int) $oldTicket->id, $ids, true), 'the portal must list the old ticket');
            FsTest::assert(in_array((int) $newTicket->id, $ids, true), 'the portal must list the new ticket');
        });

        FsTest::case('a_new_customer_is_still_linked_to_a_verified_account_with_its_email', function () use (
            $becomeUser, $register, $marker, $adminId
        ) {
            $becomeUser($adminId);
            $email = $marker . '-link-owner@example.invalid';
            $ownerId = $register('link-owner', $email);
            FsTest::assert(!EmailClaimService::isUnverified($ownerId), 'precondition: an administrator-made account is verified');

            $customer = FsFactory::adoptRestCustomer(CustomerService::findOrCreate(['email' => $email]));
            FsTest::assertSame($ownerId, (int) $customer->user_id, 'a verified account must be linked as before');
        });

        FsTest::case('an_agent_email_edit_does_not_link_an_unverified_account', function () use (
            $becomeUser, $register, $marker, $adminId
        ) {
            $becomeUser($adminId);
            $attackerId = $register('edit-attacker', $marker . '-edit-attacker@example.invalid');
            $email = $marker . '-edit-victim@example.invalid';
            $becomeUser($attackerId);
            wp_update_user(['ID' => $attackerId, 'user_email' => $email]);
            FsTest::assert(EmailClaimService::isUnverified($attackerId), 'precondition: the self-service change is unverified');

            // Custom registration fields turn on the link-by-email in update().
            $customKeys = function () {
                return ['city'];
            };
            add_filter('fluent_support/custom_registration_form_fields_key', $customKeys);
            $becomeUser($adminId);
            try {
                $customer = FsFactory::customer(['email' => $marker . '-edit-old@example.invalid', 'user_id' => null]);
                CustomerService::update($customer, ['email' => $email, 'first_name' => 'Victim', 'city' => 'Dhaka']);
            } finally {
                remove_filter('fluent_support/custom_registration_form_fields_key', $customKeys);
            }

            FsTest::assert(empty(Customer::find($customer->id)->user_id),
                'an agent changing the email must not link an account whose email is unverified');
            FsTest::assert(get_user_meta($attackerId, 'city', true) === '', 'the unverified account must not get the custom field');
        });

        FsTest::case('an_imported_agent_is_not_linked_to_an_unverified_account', function () use (
            $becomeUser, $register, $marker, $adminId
        ) {
            $becomeUser($adminId);
            $attackerId = $register('import-attacker', $marker . '-import-attacker@example.invalid');
            $email = $marker . '-import-agent@example.invalid';
            $becomeUser($attackerId);
            wp_update_user(['ID' => $attackerId, 'user_email' => $email]);
            FsTest::assert(EmailClaimService::isUnverified($attackerId), 'precondition: the self-service change is unverified');

            $importer = new class extends \FluentSupport\App\Modules\TicketImport\Importers\BaseImporter {
                public function stats() { return []; }
                public function doMigration($page, $handler) { return []; }
                public function deleteTickets($page) { return []; }
                public function personFor($personData, $type) { return $this->getPerson($personData, $type); }
            };

            $becomeUser($adminId);
            $agent = $importer->personFor(['email' => $email, 'first_name' => 'Imported'], 'agent');
            try {
                FsTest::assert($agent && $agent->exists, 'the importer creates the agent');
                FsTest::assert(empty($agent->user_id), 'an imported agent must not be linked to an account whose email is unverified');
            } finally {
                if ($agent && $agent->exists && strpos((string) $agent->email, $marker) !== false) {
                    $agent->delete();
                }
            }
        });

        FsTest::case('an_unverified_account_cannot_be_added_as_an_agent', function () use (
            $becomeUser, $register, $marker, $adminId
        ) {
            // The admin types a new hire's address; an account that set it itself must not become the agent.
            $becomeUser($adminId);
            $attackerId = $register('agent-attacker', $marker . '-agent-attacker@example.invalid');
            $email = $marker . '-agent-hire@example.invalid';
            $becomeUser($attackerId);
            wp_update_user(['ID' => $attackerId, 'user_email' => $email]);
            FsTest::assert(EmailClaimService::isUnverified($attackerId), 'precondition: the self-service change is unverified');

            $becomeUser($adminId);
            $res = FsTest::rest('POST', '/agents', ['email' => $email, 'first_name' => 'Hire', 'permissions' => ['fst_view_dashboard']]);
            $made = \FluentSupport\App\Models\Agent::where('email', $email)->first();
            $granted = get_user_meta($attackerId, '_fluent_support_permissions', true);
            try {
                FsTest::assertSame(422, (int) $res['status'], 'adding an unverified account as an agent must be refused');
                FsTest::assert(!$made, 'no agent may be made for the unverified account');
                FsTest::assert(!$granted, 'the unverified account must get no agent permissions');
            } finally {
                \FluentSupport\App\Modules\PermissionManager::detachPermissions($attackerId);
                if ($made) {
                    $made->delete();
                }
            }
        });

        FsTest::case('editing_an_unlinked_agent_does_not_link_an_unverified_account', function () use (
            $becomeUser, $register, $marker, $adminId
        ) {
            // An imported agent has no account yet; saving it links the account holding its email.
            $becomeUser($adminId);
            $email = $marker . '-agent-imported@example.invalid';
            $agent = \FluentSupport\App\Models\Agent::create(['email' => $email, 'first_name' => 'Imported']);
            $attackerId = $register('agent-edit-attacker', $marker . '-agent-edit-attacker@example.invalid');
            $becomeUser($attackerId);
            wp_update_user(['ID' => $attackerId, 'user_email' => $email]);
            FsTest::assert(EmailClaimService::isUnverified($attackerId), 'precondition: the self-service change is unverified');

            $becomeUser($adminId);
            try {
                $res = FsTest::rest('PUT', '/agents/' . $agent->id, ['first_name' => 'Imported', 'permissions' => ['fst_view_dashboard']]);
                FsTest::assertSame(422, (int) $res['status'], 'saving the agent must be refused while the account is unverified');
                FsTest::assert(strpos((string) ($res['data']['message'] ?? ''), 'not verified') !== false, 'the refusal must say the email is unverified');
                FsTest::assert(empty(\FluentSupport\App\Models\Agent::find($agent->id)->user_id), 'the agent must not be linked to the unverified account');
                FsTest::assert(!get_user_meta($attackerId, '_fluent_support_permissions', true), 'the unverified account must get no agent permissions');
            } finally {
                \FluentSupport\App\Modules\PermissionManager::detachPermissions($attackerId);
                \FluentSupport\App\Models\Agent::where('id', $agent->id)->delete();
            }
        });

        FsTest::case('the_verify_screen_creates_no_customer_record', function () use (
            $becomeUser, $register, $marker
        ) {
            $becomeUser(0);
            $userId = $register('reg-norecord', $marker . '-reg-norecord@example.invalid');

            $becomeUser($userId);
            (new CustomerPortalHandler())->renderPortal();
            FsTest::assert(!Customer::where('user_id', $userId)->exists(),
                'no customer record may be made for an unverified account');
        });

        FsTest::case('the_verification_link_opens_the_portal_and_adopts_old_tickets', function () use (
            $becomeUser, $register, $unlinkedWithTicket, $marker, $portalStatus
        ) {
            $email = $marker . '-reg-owner@example.invalid';
            list($customer) = $unlinkedWithTicket($email);

            $becomeUser(0);
            $ownerId = $register('reg-owner', $email);
            $otherId = $register('reg-other', $marker . '-reg-other@example.invalid');

            $token = EmailClaimService::buildToken(0, $ownerId, $email, $email, time() + 3600);

            $becomeUser($otherId);
            FsTest::assertSame('wrong_account', EmailClaimService::resolveClaim($token)['status'],
                'a verification link must do nothing for another signed-in account');

            $becomeUser($ownerId);
            $resolved = EmailClaimService::resolveClaim($token);
            FsTest::assertSame('ok', $resolved['status'], 'the account the link was sent to must resolve it');

            $announced = [];
            $listener = function ($data) use (&$announced) {
                $announced[] = $data;
            };
            add_action('fluent/user_email_verified', $listener);
            // ExternalPages::handleEmailClaim() does exactly this after resolving.
            $status = EmailClaimService::confirmInboxProof($resolved['user_id'], $resolved['email'], $resolved['customer']);
            EmailClaimService::announceEmailVerified($resolved['user_id'], $resolved['email'], 'claim_link');
            remove_action('fluent/user_email_verified', $listener);

            FsTest::assertSame('confirmed', $status, 'a resolved link must confirm');
            FsTest::assert(!EmailClaimService::isUnverified($ownerId), 'confirming must remove the unverified mark');
            FsTest::assertSame($ownerId, (int) Customer::find($customer->id)->user_id, 'the old customer record must be adopted');
            FsTest::assertSame(200, $portalStatus(), 'the portal must open after verification');
            FsTest::assertSame('fluent-support', $announced ? $announced[0]['source'] : null,
                'the other Fluent plugins must hear about the proof');
        });

        FsTest::case('the_mailed_verification_link_works', function () use (
            $becomeUser, $register, $unlinkedWithTicket, $marker
        ) {
            $email = $marker . '-reg-mailed@example.invalid';
            list($customer) = $unlinkedWithTicket($email);
            $becomeUser(0);
            $userId = $register('reg-mailed', $email);

            $becomeUser($userId);
            FsTest::interceptMail();
            $result = EmailClaimService::issue(EmailClaimService::getDivergence());
            if ($result === 'no_portal') {
                FsTest::skip('no customer portal page in the lab');
                return;
            }
            FsTest::assertSame('', $result, 'issue() must send the link');

            $mails = FsTest::sentMails();
            preg_match('/fs_claim=([A-Za-z0-9_-]+)/', html_entity_decode((string) $mails[0]['message']), $m);
            $resolved = EmailClaimService::resolveClaim(isset($m[1]) ? $m[1] : '');
            FsTest::assertSame('ok', $resolved['status'], 'the mailed link must resolve for the account');
            EmailClaimService::confirmInboxProof($resolved['user_id'], $resolved['email'], $resolved['customer']);
            FsTest::assertSame($userId, (int) Customer::find($customer->id)->user_id, 'the record must be adopted');
        });

        FsTest::case('proven_registrations_are_verified_at_once', function () use (
            $becomeUser, $register, $unlinkedWithTicket, $marker, $adminId
        ) {
            // A user manager creating the account for its owner.
            $email = $marker . '-reg-staff@example.invalid';
            list($customer) = $unlinkedWithTicket($email);
            $becomeUser($adminId);
            $userId = $register('reg-staff', $email);
            FsTest::assert(!EmailClaimService::isUnverified($userId), 'an administrator-created account must be verified');
            FsTest::assertSame($userId, (int) Customer::find($customer->id)->user_id, 'and adopt the customer on its email');

            // Our portal signup, after its emailed code.
            $email = $marker . '-reg-signup@example.invalid';
            list($customer) = $unlinkedWithTicket($email);
            $becomeUser(0);
            EmailClaimService::$provenSignupEmail = $email;
            try {
                $userId = $register('reg-signup', $email);
            } finally {
                EmailClaimService::$provenSignupEmail = '';
            }
            FsTest::assert(!EmailClaimService::isUnverified($userId), 'a portal signup with a code must be verified');
            FsTest::assertSame($userId, (int) Customer::find($customer->id)->user_id, 'and adopt the customer on its email');

            // FluentAuth's signup, which fires this only after its code check.
            $email = $marker . '-reg-fluentauth@example.invalid';
            list($customer) = $unlinkedWithTicket($email);
            do_action('fluent_auth/before_creating_user', ['email' => $email]);
            try {
                $userId = $register('reg-fluentauth', $email);
            } finally {
                // did_action() lasts the whole request; later cases are web registrations.
                global $wp_actions;
                unset($wp_actions['fluent_auth/before_creating_user']);
            }
            FsTest::assert(!EmailClaimService::isUnverified($userId), 'a FluentAuth signup must be verified');
            FsTest::assertSame($userId, (int) Customer::find($customer->id)->user_id, 'and adopt the customer on its email');
        });

        FsTest::case('the_link_filter_keeps_records_unlinked_but_a_proven_email_verified', function () use (
            $becomeUser, $register, $unlinkedWithTicket, $marker, $adminId
        ) {
            $email = $marker . '-reg-veto@example.invalid';
            list($customer) = $unlinkedWithTicket($email);

            add_filter('fluent_support/link_customer_on_user_register', '__return_false');
            $becomeUser($adminId);
            try {
                $userId = $register('reg-veto', $email);
            } finally {
                remove_filter('fluent_support/link_customer_on_user_register', '__return_false');
            }

            FsTest::assert(empty(Customer::find($customer->id)->user_id), 'the filter must keep the customer unlinked');
            FsTest::assert(!EmailClaimService::isUnverified($userId),
                'a proven registration must still be verified with linking turned off');
        });

        FsTest::case('inbox_proof_from_other_plugins_verifies_the_email', function () use (
            $becomeUser, $register, $unlinkedWithTicket, $marker
        ) {
            $proofs = [
                'fluent-crm' => function ($user) {
                    do_action('fluent/user_email_verified', [
                        'user_id' => $user->ID, 'email' => $user->user_email, 'source' => 'fluent-crm', 'method' => 'email_click'
                    ]);
                },
                'fluent-auth' => function ($user) {
                    do_action('fluent_auth/email_verified', $user);
                },
                'woocommerce-reset' => function ($user) {
                    do_action('woocommerce_customer_reset_password', $user);
                },
            ];

            foreach ($proofs as $slug => $prove) {
                $email = $marker . '-reg-' . $slug . '@example.invalid';
                list($customer) = $unlinkedWithTicket($email);

                $becomeUser(0);
                $userId = $register('reg-' . $slug, $email);
                $prove(get_user_by('ID', $userId));

                FsTest::assert(!EmailClaimService::isUnverified($userId), $slug . ': proof must remove the mark');
                FsTest::assertSame($userId, (int) Customer::find($customer->id)->user_id,
                    $slug . ': proof must adopt the customer on the email');
            }
        });

        FsTest::case('proof_of_another_address_or_our_own_announcement_does_nothing', function () use (
            $becomeUser, $register, $marker
        ) {
            $becomeUser(0);
            $userId = $register('reg-mismatch', $marker . '-reg-mismatch@example.invalid');

            do_action('fluent/user_email_verified', [
                'user_id' => $userId, 'email' => $marker . '-reg-elsewhere@example.invalid', 'source' => 'fluent-crm', 'method' => 'email_click'
            ]);
            FsTest::assert(EmailClaimService::isUnverified($userId), 'proof of another address must not verify the account');

            do_action('fluent/user_email_verified', [
                'user_id' => $userId, 'email' => $marker . '-reg-mismatch@example.invalid', 'source' => 'fluent-support', 'method' => 'claim_link'
            ]);
            FsTest::assert(EmailClaimService::isUnverified($userId), 'our own announcement must not count a second time');
        });

        FsTest::case('a_wordpress_password_reset_counts_only_with_the_emailed_key', function () use (
            $becomeUser, $register, $marker
        ) {
            $cookieName = 'wp-resetpass-' . COOKIEHASH;
            $becomeUser(0);

            // reset_password() called with no emailed key, as other code may do.
            $userId = $register('reg-nokey', $marker . '-reg-nokey@example.invalid');
            reset_password(get_user_by('ID', $userId), wp_generate_password(20));
            FsTest::assert(EmailClaimService::isUnverified($userId), 'a reset without the emailed key must not verify');

            // A valid key for another account, and mismatched keys.
            $victimId = $register('reg-otherkey', $marker . '-reg-otherkey@example.invalid');
            $keyHolder = get_user_by('ID', $register('reg-keyholder', $marker . '-reg-keyholder@example.invalid'));
            $holderKey = get_password_reset_key($keyHolder);
            foreach ([
                'another account key' => [$keyHolder->user_login . ':' . $holderKey, $holderKey],
                'mismatched keys'     => [$keyHolder->user_login . ':' . $holderKey, $holderKey . 'x'],
            ] as $label => $pair) {
                $_COOKIE[$cookieName] = $pair[0];
                $_POST['rp_key'] = $pair[1];
                try {
                    reset_password(get_user_by('ID', $victimId), wp_generate_password(20));
                } finally {
                    unset($_COOKIE[$cookieName], $_POST['rp_key']);
                }
                FsTest::assert(EmailClaimService::isUnverified($victimId), $label . ' must not verify this account');
            }

            // wp-login.php's reset form: the key comes back in the cookie and the post.
            $userId = $register('reg-withkey', $marker . '-reg-withkey@example.invalid');
            $user = get_user_by('ID', $userId);
            $key = get_password_reset_key($user);
            $_COOKIE[$cookieName] = $user->user_login . ':' . $key;
            $_POST['rp_key'] = $key;
            try {
                reset_password($user, wp_generate_password(20));
            } finally {
                unset($_COOKIE[$cookieName], $_POST['rp_key']);
            }
            FsTest::assert(!EmailClaimService::isUnverified($userId), 'a reset with the emailed key must verify');
        });

        FsTest::case('a_self_service_email_change_closes_the_portal_until_verified', function () use (
            $becomeUser, $register, $marker, $adminId, $portalStatus
        ) {
            // Alice has a record and changes her email herself, with no check.
            $oldEmail = $marker . '-reg-alice-old@example.invalid';
            $newEmail = $marker . '-reg-alice-new@example.invalid';
            $becomeUser($adminId);
            $userId = $register('reg-alice', $oldEmail);
            $alice = FsFactory::customer(['email' => $oldEmail, 'user_id' => $userId]);

            $becomeUser($userId);
            FsTest::assertSame(200, $portalStatus(), 'a verified account must reach its portal');
            wp_update_user(['ID' => $userId, 'user_email' => $newEmail]);
            FsTest::assert(EmailClaimService::isUnverified($userId), 'an unchecked email change must mark the account');
            FsTest::assert($portalStatus() >= 400, 'and close the portal');

            // Mail to her old address still reaches her record.
            $becomeUser($adminId);
            FsTest::assertSame((int) $alice->id, (int) CustomerService::findOrCreate(['email' => $oldEmail])->id,
                'mail to the old address must still reach her record');

            // Verifying the new address reopens it and moves her record.
            EmailClaimService::confirmInboxProof($userId, $newEmail);
            FsTest::assertSame($newEmail, (string) Customer::find($alice->id)->email, 'the record must move to the verified address');
            $becomeUser($userId);
            FsTest::assertSame(200, $portalStatus(), 'the portal must reopen');
            $becomeUser($adminId);
        });

        FsTest::case('an_administrator_email_change_does_not_close_the_portal', function () use (
            $becomeUser, $register, $marker, $adminId
        ) {
            $becomeUser($adminId);
            $userId = $register('reg-adminchange', $marker . '-reg-adminchange@example.invalid');
            wp_update_user(['ID' => $userId, 'user_email' => $marker . '-reg-adminchange-new@example.invalid']);
            FsTest::assert(!EmailClaimService::isUnverified($userId), 'an administrator change must not mark the account');
        });

        FsTest::case('accounts_without_the_mark_keep_their_portal', function () use (
            $becomeUser, $marker, $adminId, $portalStatus
        ) {
            // Every account that existed before this release has no mark.
            $becomeUser($adminId);
            $userId = (int) wp_insert_user([
                'user_login' => $marker . '-reg-legacy', 'user_email' => $marker . '-reg-legacy@example.invalid',
                'user_pass' => wp_generate_password(20), 'role' => 'subscriber',
            ]);
            delete_user_meta($userId, EmailClaimService::UNVERIFIED_META_KEY);
            FsFactory::customer(['email' => $marker . '-reg-legacy@example.invalid', 'user_id' => $userId]);

            $becomeUser($userId);
            FsTest::assertSame(200, $portalStatus(), 'an account with no mark must keep its portal');
            $becomeUser($adminId);
            wp_delete_user($userId);
        });

        FsTest::case('confirming_keeps_the_established_record_and_its_block', function () use (
            $becomeUser, $register, $marker
        ) {
            $email = $marker . '-reg-kept@example.invalid';
            $old = FsFactory::customer(['email' => $email, 'user_id' => null, 'note' => 'agent note ' . $marker, 'status' => 'inactive']);
            $oldTicket = FsFactory::ticket(['customer_id' => $old->id]);

            $becomeUser(0);
            $userId = $register('reg-kept', $email);
            // Piping linked a newer record to the account while it was unverified.
            $newer = FsFactory::customer(['email' => $email, 'user_id' => $userId]);
            $newerTicket = FsFactory::ticket(['customer_id' => $newer->id]);

            EmailClaimService::confirmInboxProof($userId, $email);

            $kept = Customer::find($old->id);
            FsTest::assertSame($userId, (int) $kept->user_id, 'the older record must be the one linked');
            FsTest::assert(strpos((string) $kept->note, 'agent note ' . $marker) === 0, 'its note must be kept, first');
            FsTest::assert($kept->isBlocked(), 'its block must be kept');
            FsTest::assertSame((int) $old->id, (int) Ticket::find($oldTicket->id)->customer_id, 'its ticket must stay');
            FsTest::assertSame((int) $old->id, (int) Ticket::find($newerTicket->id)->customer_id, 'the newer ticket must move to it');
            FsTest::assert(!Customer::find($newer->id), 'the emptied newer record must be removed');
        });

        FsTest::case('a_merge_keeps_both_notes_and_conflicting_details', function () use (
            $becomeUser, $register, $marker
        ) {
            $email = $marker . '-reg-notes@example.invalid';
            $old = FsFactory::customer(['email' => $email, 'user_id' => null, 'note' => 'old note ' . $marker, 'city' => 'Dhaka']);
            $becomeUser(0);
            $userId = $register('reg-notes', $email);
            $newer = FsFactory::customer(['email' => $email, 'user_id' => $userId, 'note' => 'newer note ' . $marker, 'city' => 'Sylhet']);

            EmailClaimService::confirmInboxProof($userId, $email);

            $note = (string) Customer::find($old->id)->note;
            FsTest::assert(strpos($note, 'old note ' . $marker) !== false, 'the surviving record must keep its own note');
            FsTest::assert(strpos($note, 'newer note ' . $marker) !== false, 'the merged record note must be kept');
            FsTest::assert(strpos($note, 'city: Sylhet') !== false, 'a conflicting detail must be kept in the note');
            FsTest::assertSame('Dhaka', (string) Customer::find($old->id)->city, 'the surviving record keeps its own city');
        });

        FsTest::case('verification_works_with_address_moves_turned_off', function () use (
            $becomeUser, $register, $unlinkedWithTicket, $marker
        ) {
            $email = $marker . '-reg-claimsoff@example.invalid';
            list($customer) = $unlinkedWithTicket($email);
            $becomeUser(0);
            $userId = $register('reg-claimsoff', $email);

            // The button needs a portal URL; the lab may have no portal page.
            $portalUrl = function () {
                return home_url('/support');
            };
            add_filter('fluent_support/enable_email_claim', '__return_false');
            add_filter('fluent_support/portal_base_url', $portalUrl);
            $becomeUser($userId);
            try {
                $offer = EmailClaimService::getDivergence();
                FsTest::assertSame('unverified', $offer ? $offer['reason'] : null, 'the verify offer must stay on');
                $html = (new CustomerPortalHandler())->renderPortal();
                FsTest::assert(strpos($html, 'fs_email_claim_button') !== false, 'the verify screen must have its button');
                $token = EmailClaimService::buildToken(0, $userId, $email, $email, time() + 3600);
                FsTest::assertSame('ok', EmailClaimService::resolveClaim($token)['status'], 'the verification link must work');
            } finally {
                remove_filter('fluent_support/enable_email_claim', '__return_false');
                remove_filter('fluent_support/portal_base_url', $portalUrl);
            }
        });

        FsTest::case('a_fluentauth_site_that_may_skip_its_email_check_is_not_trusted', function () use (
            $becomeUser, $register, $unlinkedWithTicket, $marker
        ) {
            $email = $marker . '-reg-fa-nocheck@example.invalid';
            list($customer) = $unlinkedWithTicket($email);
            $becomeUser(0);
            add_filter('fluent_auth/verify_signup_email', '__return_false');
            do_action('fluent_auth/before_creating_user', ['email' => $email]);
            try {
                $userId = $register('reg-fa-nocheck', $email);
            } finally {
                remove_filter('fluent_auth/verify_signup_email', '__return_false');
                global $wp_actions;
                unset($wp_actions['fluent_auth/before_creating_user']);
            }
            FsTest::assert(EmailClaimService::isUnverified($userId), 'a FluentAuth signup that may skip its check must stay unverified');
            FsTest::assert(empty(Customer::find($customer->id)->user_id), 'and adopt nothing');
        });

        FsTest::case('an_unverified_account_gets_no_attachment_by_ownership', function () use (
            $becomeUser, $register, $marker
        ) {
            $email = $marker . '-reg-attach@example.invalid';
            $becomeUser(0);
            $userId = $register('reg-attach', $email);
            // Piping linked a record to the account while it was unverified.
            $record = FsFactory::customer(['email' => $email, 'user_id' => $userId]);
            $ticket = FsFactory::ticket(['customer_id' => $record->id, 'privacy' => 'private']);
            $attachment = Attachment::create([
                'ticket_id' => $ticket->id, 'person_id' => $record->id, 'file_type' => 'text/plain',
                'title' => 'note.txt', 'driver' => 'local', 'status' => 'active', 'file_path' => '/nonexistent',
            ]);

            $canView = new \ReflectionMethod(ExternalPages::class, 'canViewWithoutSignature');
            $canView->setAccessible(true);
            $becomeUser($userId);
            try {
                FsTest::assert(!$canView->invoke(new ExternalPages(), $attachment), 'an unverified account must not open the attachment');
                EmailClaimService::clearUnverified($userId);
                FsTest::assert($canView->invoke(new ExternalPages(), $attachment), 'once verified it may');
            } finally {
                Attachment::where('id', $attachment->id)->delete();
            }
        });

        FsTest::case('a_signed_ticket_link_opens_for_an_unverified_account', function () use (
            $becomeUser, $register, $marker
        ) {
            if (!\FluentSupport\App\Services\Helper::isPublicSignedTicketEnabled()) {
                FsTest::skip('signed ticket links are off in the lab');
                return;
            }
            $becomeUser(0);
            $userId = $register('reg-signed', $marker . '-reg-signed@example.invalid');
            $becomeUser($userId);
            $_REQUEST['fs_view'] = 'ticket';
            $_REQUEST['support_hash'] = 'abc';
            $_REQUEST['ticket_id'] = 1;
            try {
                $html = (new CustomerPortalHandler())->renderPortal();
            } finally {
                unset($_REQUEST['fs_view'], $_REQUEST['support_hash'], $_REQUEST['ticket_id']);
            }
            FsTest::assert(strpos($html, 'fs_email_verify_screen') === false, 'a signed ticket link must not hit the verify screen');
            FsTest::assert(!Customer::where('user_id', $userId)->exists(), 'and must not make the account a customer record');
        });

        FsTest::case('turning_verification_off_restores_the_old_behavior', function () use (
            $becomeUser, $register, $unlinkedWithTicket, $marker, $portalStatus
        ) {
            $email = $marker . '-reg-optout@example.invalid';
            list($customer) = $unlinkedWithTicket($email);

            add_filter('fluent_support/require_email_verification', '__return_false');
            $becomeUser(0);
            try {
                $userId = $register('reg-optout', $email);
                FsTest::assertSame($userId, (int) Customer::find($customer->id)->user_id,
                    'with verification off, registration must link the records at once');
                FsTest::assert(!EmailClaimService::isUnverified($userId), 'and the account must not count as unverified');
                $becomeUser($userId);
                FsTest::assertSame(200, $portalStatus(), 'and the portal must open');
            } finally {
                remove_filter('fluent_support/require_email_verification', '__return_false');
            }
        });

        FsTest::case('a_failed_save_does_not_report_verification', function () use (
            $becomeUser, $register, $marker
        ) {
            // The account's record is on an older address; confirming must move it.
            $oldEmail = $marker . '-reg-savefail-old@example.invalid';
            $newEmail = $marker . '-reg-savefail-new@example.invalid';
            $becomeUser(0);
            $userId = $register('reg-savefail', $newEmail);
            $record = FsFactory::customer(['email' => $oldEmail, 'user_id' => $userId]);

            // A listener cancels the save of this one record (the ORM allows it).
            static $blockId = 0;
            static $registered = false;
            $blockId = (int) $record->id;
            if (!$registered) {
                Customer::updating(function ($model) use (&$blockId) {
                    return (int) $model->id === $blockId ? false : null;
                });
                $registered = true;
            }

            try {
                $status = EmailClaimService::confirmInboxProof($userId, $newEmail);
            } finally {
                $blockId = 0;
            }

            FsTest::assertSame('failed', $status, 'a failed save must not report verification');
            FsTest::assertSame($oldEmail, (string) Customer::find($record->id)->email, 'the record keeps its address');
            FsTest::assert(EmailClaimService::isUnverified($userId), 'the mark must stay so the account can retry');
        });
    } finally {
        remove_filter('fluent_support/registration_email_verified', $webRegistration, 10);
        $becomeUser($adminId);

        require_once ABSPATH . 'wp-admin/includes/user.php';
        foreach ($userIds as $userId) {
            delete_user_meta($userId, EmailClaimService::UNVERIFIED_META_KEY);
            wp_delete_user($userId);
        }
    }
};
