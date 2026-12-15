<?php

/**
 * Contains functions used in the back end and the front end
 *
 * @version    4.7.8
 * @package    com_ra_mailman
 * @author     charles

 * 25/02/26 CB restructured buildMessage to build the email as a whole, with header and footer,
 *             so that the event invitation can be included in the correct place
 * 16/03/26 CB changes for sub-set
 * 19/03/26 CB Deleted sendEmail (always used ToolsHelper->sendEmail)
 * 06/05/26 CB 4.7.2 catch blank $list_id in getOwnerId
 * 19/05.26 CB delete reference to logging emails, recognise batch_mode, stop duplicate jobs
 * 20/05/26 CB add recipients
 * 05/06/26 CB Only show mailman reports if add access
 * 07/06/26 CB show Email exceptions
 * 08/06/26 CB change literal in showSubscriptionDetails
 * 15/06/26 CB lookupMember
 * 23/06/26 CB Tweak showSubscriptionDetails
 * 28/06/26 CB optionally over-ride send_to, draft emails
 * 23/10/26 CB Get logo for Organisations if multi-site
 * 07/12/26 CB encodeToken / decodeToken use com_ra_tools TokenHelper (encrypted), replacing encode / decode
 * 07/12/26 CB decodeToken accepts old-style tokens until LEGACY_TOKEN_CUTOFF (01/02/27)
 * 07/12/26 CB decodeToken rejects tokens older than validity_unsubscribe / validity_subscription
 * 07/12/26 CB getEmailSetup takes website from com_ra_tools options
 */

namespace Ramblers\Component\Ra_mailman\Site\Helpers;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Helper\ContentHelper;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Object\CMSObject;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Ramblers\Component\Ra_events\Site\Helpers\BookingHelper;
use Ramblers\Component\Ra_mailman\Site\Helpers\SubscriptionHelper;
use Ramblers\Component\Ra_tools\Site\Helpers\TokenHelper;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsTable;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsHelper;

class Mailhelper {

    const SEND_DELAY_MINUTES = 5; // minimum wait after clicking Send before any email is actually dispatched

    public $batch_mode = false; // if true, messages are added to $this->messages instead of enqueued, for display at the end of the batch process
    public $message;
    public $messages;
    public $user;
    public $user_id;   // this is reduntant
    private $bookingHelper;
    private $config_group;
    private $event_id;
    private $footer;
    protected $db;
    protected $attachments;
    protected $email_title;
    protected $app;
    protected $toolsHelper;
    protected $query;

    public function __construct() {
        $this->db = Factory::getContainer()->get(DatabaseInterface::class);
        $this->toolsHelper = new ToolsHelper;
        $this->app = Factory::getApplication();
        $this->user = $this->app->getSession()->get('user');
        $this->user_id = $this->user->id;
    }

    public function buildEmailHeader($setup = null) {
        /*
         * Builds the header fragment for the outgoing HTML email.
         * The outer HTML wrapper is added later by ToolsHelper::sendEmail().
         */

        if (is_null($setup)) {
            $setup = $this->getEmailSetup();
        }

        if ($setup === false) {
            return '';
        }

        $logo = $this->getLogoPath($setup->logo_file);
        $logo_align = $setup->logo_align;
        $text_align = ($logo_align === 'right') ? 'left' : 'right';
        $flex_direction = ($logo_align === 'right') ? 'row' : 'row-reverse';

// Set the header container using flexbox for responsive layout.
        $header = '<div style="';
        $header .= 'display: flex; ';
        $header .= 'flex-direction: ' . $flex_direction . '; ';
        $header .= 'justify-content: space-between; ';
        $header .= 'align-items: center; ';
        $header .= 'gap: 20px; ';
        $header .= 'background: ' . $setup->colour_header . '; ';
        $header .= 'border-radius: 5%; ';
        $header .= 'padding: 20px; ';
        $header .= 'box-sizing: border-box; ';
        $header .= 'width: 100%; ';
        $header .= 'max-width: 100%; ';
        $header .= 'overflow: hidden; ';
        $header .= '">';

//      Set the header text block.
        $header .= '<div style="flex: 1 1 auto; text-align: ' . $text_align . '; min-width: 0; overflow-wrap: break-word;">';
        $header .= $setup->email_header;
        $header .= '</div>';

//      Add the logo block if a file is configured.
        if (($logo != '') && file_exists(JPATH_ROOT . $logo)) {
            $header .= '<a href="' . $setup->website . '" style="flex-shrink: 0; display: flex;">';
            $header .= '<img src="' . $this->resizeAndEncodeImageAsDataUri(JPATH_ROOT . $logo, $setup->width, $setup->height) . '" ';
            // Some mail clients (e.g. Spark) strip/ignore the style attribute on images
            // and only honour real HTML width/height attributes - set both so the
            // configured size is respected everywhere.
            $header .= 'width="' . $setup->width . '" height="' . $setup->height . '" ';
            $header .= 'style="height: ' . $setup->height . 'px; width: ' . $setup->width . 'px; display: block; max-width: 100%;" ';
            $header .= 'alt="Logo">';
            $header .= '</a>';
        } elseif ($logo != '') {
            Factory::getApplication()->enqueueMessage('Logo file "' . $logo . '" not found', 'warning');
        }

        $header .= '</div>';
        return $header;
    }

    public function buildMenu() {
//      Invoked from com_ra_tools / Admin / dashboard
//      set callback in globals so organisation can return as appropriate after configuration
        $app = Factory::getApplication();
        $app->setUserState('com_ra_mailman.reports.callback', 'dashboard');
        $canDo = ContentHelper::getActions('com_ra_tools');
        $super = $this->toolsHelper->isSuperUser();
        // find current scope
        $code = $this->getDefaultGroup();
        echo 'Hi ' . $this->user->name . ', your default Group is ';
        if (empty($code)) {
            echo 'not set';
        } else {
            echo $code;
        }
        if ($super) {
            echo ', you are a SuperUser';
        }
        if (!empty($code) && $code !== 'N') {
            $sql = 'SELECT id, name ';
            $sql .= 'FROM #__ra_organisations ';
            $sql .= 'WHERE code=' . $this->db->quote($code);
            $item = $this->toolsHelper->getItem($sql);
            $subheading = $code . ' ' . (!empty($item->name) ? htmlspecialchars($item->name) : 'N/A');
        } else {
            $subheading = 'All records';
        }

        if ($canDo->get('core.create')) {
            $text = '<h3>System Tools</h3>';
            $text .= '<ul>';
//            $this->user = $this->getCurrentUser();
//            if ($this->user->id == 1) {
            $text .= '<li><a href="index.php?option=com_ra_tools&view=clusters" target="_self">Clusters</a></li>';
            //}
            $text .= '<li><a href="index.php?option=com_ra_members&view=organisations" target="_self">Areas and Groups</a></li>';
            if ($super) {
                $text .= '<li><a href="index.php?option=com_ra_tools&view=apisites" target="_self">API sites</a></li>';
            }
            if (ComponentHelper::isEnabled('com_ra_delivery', true)) {
                $text .= '<li><a href="index.php?option=com_ra_delivery" target="_self">List Email exceptions</a></li>';
            }
//            $text .= '<li><a href="index.php?option=com_ra_mailman&amp;view=profiles" target="_self">MailMan Users</a></li>';
            $text .= '<li><a href="index.php?option=com_ra_tools&amp;view=reports" target="_self">System Reports</a></li>';
            $versions = $this->toolsHelper->getVersions('com_ra_mailman');
            $text .= '<li><a href="index.php?option=com_config&view=component&component=com_ra_mailman" target="_self">';
            $text .= "Configure system defaults (version " . $versions->component . ")</a></li>" . PHP_EOL;
// Only loads NS03
//           $text .= '<li><a href="index.php?option=com_ra_mailman&task=profiles.load" target="_self">Test data load</a></li>';
            $text .= '</ul>';
        }
        $text .= '<h4>Scope ' . $subheading . '</h4>';
        if (ComponentHelper::isEnabled('com_ra_members', true)) {
            $canDo = ContentHelper::getActions('com_ra_members');
            if ($canDo->get('core.create')) {
                $text .= '<h3>Members</h3>';
                $text .= '<ul>';

                $text .= '<li><a href="index.php?option=com_ra_members&view=members" target="_self">Members</a></li>';
                $text .= '<li><a href="index.php?option=com_ra_members&amp;view=roles" target="_self">Roles</a></li>';
                $text .= '<li><a href="index.php?option=com_ra_tools&amp;view=users" target="_self">Users</a></li>';
                $text .= '<li><a href="index.php?option=com_ra_members&amp;view=reports" target="_self">Membership Reports</a></li>';
                $versions = $this->toolsHelper->getVersions('com_ra_members');
                $text .= '<li><a href="index.php?option=com_config&view=component&component=com_ra_members" target="_self">';
                $text .= "Configure system defaults (version " . $versions->component . ")</a></li>" . PHP_EOL;
//            $text .= '<li><a href="index.php?option=com_ra_mailman&task=profiles.load" target="_self">Test data load</a></li>';
                $text .= '</ul>';
            }
        }

        $text .= '<h3>Mail Manager</h3>';

        $text .= '<ul>';
        $text .= '<li><a href="index.php?option=com_ra_mailman&view=mail_lsts" target="_self">Mailing lists</a></li>';
        $text .= '<li><a href="index.php?option=com_ra_mailman&amp;view=mailshots" target="_self">Mailshots</a></li>';
        $canDo = ContentHelper::getActions('com_ra_mailman');
        if ($canDo->get('core.create')) {
            $text .= '<li><a href="index.php?option=com_ra_mailman&amp;view=recipients" target="_self">Recipients</a></li>';
            $text .= '<li><a href="index.php?option=com_ra_mailman&amp;view=reports" target="_self">Mailman Reports</a></li>';
            $text .= '<li><a href="index.php?option=com_ra_mailman&amp;view=subscriptions" target="_self">Subscriptions</a></li>';
            $area_code = substr($code, 0, 2);
            $area = $this->toolsHelper->getItem('SELECT id,name FROM #__ra_organisations WHERE code="' . $area_code . '"');
            if (!empty($area->id)) {
                $label = $area_code . ' ' . $area->name;
                //            $text .= '<li><a href="index.php?option=com_ra_mailman&view=reports&area=' . $area_code . '" target="_self">Area reports</a></li>';
                $text .= '<li>Configure email settings for <a href="index.php?option=com_ra_members&view=organisation&layout=edit&callback=dashboard&id=' . $area_id . ' " target="_self">' . $label . '</a></li>';
            }
            $label = $code . ' ' . $this->toolsHelper->lookupGroup($code);
            $text .= '<li>Configure email settings for <a href="index.php?option=com_ra_members&view=organisation&layout=edit&callback=dashboard&id=' . (!empty($item->id) ? $item->id : '') . ' " target="_self">' . $label . '</a></li>';
        }
        if ($this->toolsHelper->isSuperuser()) {

//            $text .= '<li>(DB version is ' . $versions->db_version . ')</li>';
        }
        $text .= '</ul>' . PHP_EOL;
        return $text;
    }

    /**
     * Who a mailshot is sent on behalf of, for its sign-off; '' for none.
     *
     * - A contact is selected (and it isn't the author): "Position - Name"
     *   from Joomla Contacts, or just the name if no Position is set
     * - No contact, author isn't the list owner: the list owner
     * - Author is the list owner, or selected themselves: nobody
     *
     * @param   object  $item          Mailshot row from buildMessage()
     * @param   int     $signatory_id  User who last saved the mailshot
     */
    private function onBehalfOf($item, $signatory_id) {
        $contact_id = (int) ($item->contact_id ?? 0);
        if ($contact_id > 0) {
            if ($contact_id === $signatory_id) {
                return '';
            }
            $sql = 'SELECT c.con_position, c.name, p.preferred_name, u.name AS user_name ';
            $sql .= 'FROM #__users AS u ';
            $sql .= 'LEFT JOIN #__contact_details AS c ON c.user_id = u.id AND c.published = 1 ';
            $sql .= 'LEFT JOIN #__ra_profiles AS p ON p.id = u.id ';
            $sql .= 'WHERE u.id=' . $contact_id . ' ORDER BY c.id LIMIT 1';
            $contact = $this->toolsHelper->getItem($sql);
            if ($contact) {
                $role = trim((string) ($contact->con_position ?? ''));
                $name = '';
                foreach (['name', 'preferred_name', 'user_name'] as $field) {
                    if (trim((string) ($contact->$field ?? '')) !== '') {
                        $name = trim($contact->$field);
                        break;
                    }
                }
                if ($role !== '' && $name !== '' && $role !== $name) {
                    return $role . ' - ' . $name;
                }
                if ($role !== '' || $name !== '') {
                    return $role !== '' ? $role : $name;
                }
            }
        }
        if ($signatory_id === (int) $item->owner_id) {
            return '';
        }
        return (string) ($item->Owner ?? '');
    }

    public function buildMessage($mailshot_id) {
        /*
         * Builds the mailshot HTML body fragment used by sendEmail().
         * The returned fragment includes the configured header, body content and sign-off,
         * but not the outer HTML wrapper or the final footer block.
         */

// Get details of the mailing list.
        $sql = "SELECT "
                . "m.title, m.body, m.attachment, m.event_id, "
                . "m.created, m.created_by, m.modified, m.modified_by, m.date_sent, m.contact_id, "
                . "l.name, l.owner_id, l.footer, owner.email AS 'reply_to',"
                . "p.preferred_name AS 'Owner', COALESCE(NULLIF(modifier.preferred_name, ''), modifier_user.name) as 'Modifier', "
                . "COALESCE(NULLIF(creator_profile.preferred_name, ''), creator.name) as 'Creator' ";
        $sql .= 'FROM #__ra_mail_shots AS m ';
        $sql .= 'INNER JOIN `#__ra_mail_lists` AS l ON l.id = m.mail_list_id ';
        $sql .= 'LEFT JOIN #__users AS owner ON owner.id = l.owner_id ';
        $sql .= 'LEFT JOIN #__ra_profiles AS modifier ON modifier.id = m.modified_by ';
        $sql .= 'LEFT JOIN #__users AS modifier_user ON modifier_user.id = m.modified_by ';
        $sql .= 'LEFT JOIN #__users AS creator ON creator.id = m.created_by ';
        $sql .= 'LEFT JOIN #__ra_profiles AS creator_profile ON creator_profile.id = m.created_by ';
        $sql .= 'LEFT JOIN #__ra_profiles AS p ON p.id = l.owner_id ';
        $sql .= 'WHERE m.id=' . $mailshot_id;

        $item = $this->toolsHelper->getItem($sql);

        // Save the event id in case an invitation link is required.
        $this->event_id = $item->event_id;
        if ($item->event_id > 0) {
            $this->bookingHelper = new BookingHelper;
        }
        if ((is_null($item->modified_by) OR ($item->modified_by == 0))) {
            $date = HTMLHelper::_('date', $item->created, 'd M y');
            $signatory = $item->Creator;
            $signatory_id = (int) $item->created_by;
        } else {
            $date = HTMLHelper::_('date', $item->modified, 'd M y');
            $signatory = $item->Modifier;
            $signatory_id = (int) $item->modified_by;
        }

// Save the title for the email.
        $this->email_title = $item->title;

        $setup = $this->getEmailSetup();
        if ($setup === false) {
            $this->message = 'Email setup not found';
            return false;
        }

        // Build the email body fragment; ToolsHelper::sendEmail() adds the outer HTML wrapper.
        $mailshot_body = '';

        // Insert the configured email header.
        $mailshot_body .= $this->buildEmailHeader($setup);

        // Add the main email body.
        $mailshot_body .= '<div style="background: ' . $setup->colour_body;
        $mailshot_body .= '; padding-top: 10px; padding-bottom: 10px; ">';

        $mailshot_body .= $this->embedBodyImages($item->body);

        $mailshot_body .= '<br>From ' . $signatory;
        $onBehalfOf = $this->onBehalfOf($item, $signatory_id);
        if ($onBehalfOf !== '') {
            $mailshot_body .= ' on behalf of ' . htmlspecialchars($onBehalfOf, ENT_QUOTES, 'UTF-8');
        }


        // Image attachments are inlined directly into the body as base64 data URIs;
        // non-image attachments (e.g. PDF, docx, csv) are sent as real MIME attachments,
        // since forcing them through an <img> tag produced a broken image and dropped
        // the actual file.
        if ($item->attachment != '') {
            $attach_array = explode(',', $item->attachment);
            foreach ($attach_array as $file) {
                $working_file = JPATH_ROOT . '/images/com_ra_mailman/' . $file;
                if (file_exists($working_file)) {
                    $mime = @getimagesize($working_file)['mime'] ?? null;
                    if ($mime !== null) {
                        $mailshot_body .= '<div style="margin: 12px 0;">';
                        $mailshot_body .= '<img src="' . $this->encodeImageAsDataUri($working_file) . '" ';
                        $mailshot_body .= 'alt="' . htmlspecialchars($file, ENT_QUOTES, 'UTF-8') . '" style="max-width: 100%; height: auto;">';
                        $mailshot_body .= '</div>';
                    } else {
                        $this->attachments[] = $working_file;
                    }
                } else {
                    $mailshot_body .= 'File ' . $file . ' not found<br>';
                    $this->message .= $working_file . ' not found';
                }
            }
        }
        // Leave the body div open here so event content can be inserted later.
        // Footer comprises the list footer plus the system footer from the component
        // configuration. It is left open so the unsubscribe link can be appended later.
        $this->footer = '<div style="background: ' . $setup->colour_footer;
        $this->footer .= '; padding: 10px;  border-radius: 5%; ">';
        $this->footer .= $item->footer . '<br>';
        $this->footer .= $setup->system_footer;
        $this->footer .= '<br>';
        $this->footer .= 'To unsubscribe from future emails, click ';
        // N.B. final </div> not included

        return $mailshot_body;
    }

    private function canDo($option = 'core.manage') {
        // 04/11/24 this function probably not used
// Checks that the current user is authorised for the given option

        if (Factory::getApplication()->getSession()->get('user')->authorise($option, 'com_ra_mailman')) {
            return true;
        } else {
            return false;
        }
    }

    public function countAudit($user_id) {
        $sql = 'SELECT COUNT(a.id) ';
        $sql .= 'FROM `#__ra_mail_subscriptions_audit` AS a ';
        $sql .= 'INNER JOIN `#__ra_mail_subscriptions` AS s ON s.id = a.object_id ';
        $sql .= 'WHERE s.user_id=' . $user_id;
        echo $sql . '<br>';
//        $count = $toolsHelper->getValue($sql);
        return $this->toolsHelper->getValue($sql);
    }

    public function countLists($user_id) {
        $sql = 'SELECT COUNT(id) ';
        $sql .= 'FROM `#__ra_mail_subscriptions` ';
        $sql .= 'WHERE user_id=' . $user_id;
        echo $sql . '<br>';
//        $count = $toolsHelper->getValue($sql);
        return $this->toolsHelper->getValue($sql);
    }

    function countMailshots($list_id, $unsent = False) {
        $sql = 'SELECT COUNT(id) FROM `#__ra_mail_shots` ';
        $sql .= 'WHERE mail_list_id=' . $list_id;
        if ($unsent) {
            $sql .= ' AND date_sent IS NOT NULL';
        }
        return $this->toolsHelper->getValue($sql);
    }

    function countSubscribers($list_id, $author = 'N') {
        // Returns number of active subscribers for given mail list
        $sql = 'SELECT COUNT(*) ';
        $sql .= 'FROM  `#__ra_mail_lists` AS l ';
        $sql .= 'INNER JOIN #__ra_mail_subscriptions AS s ON s.list_id = l.id ';
        $sql .= 'INNER JOIN #__users AS u ON u.id = s.user_id ';
        $sql .= 'WHERE s.state=1 AND u.block=0 AND u.requireReset=0 AND l.id=' . $list_id;
        if ($author == 'Y') {
            $sql .= ' AND s.record_type=2';
        }
        return $this->toolsHelper->getValue($sql);
    }

    public function countSubscribersOutstanding($mail_shot_id) {
// returns the count of users currently subscribed to the given list
        $sql = 'SELECT COUNT(u.id)  ';
        $sql .= 'FROM #__ra_mail_shots AS m ';
        $sql .= 'INNER JOIN `#__ra_mail_lists` AS l ON l.id = m.mail_list_id ';
        $sql .= 'INNER JOIN #__ra_mail_subscriptions AS s ON s.list_id = l.id ';
        $sql .= 'INNER JOIN #__users AS u ON u.id = s.user_id ';
        $sql .= 'LEFT JOIN #__ra_mail_recipients AS mr ON mr.mailshot_id =m.id ';
        $sql .= 'AND u.id = mr.user_id ';
        $sql .= 'WHERE mr.id IS NULL ';
        $sql .= 'AND m.id=' . $mail_shot_id;
        $sql .= ' AND s.state=1';
        $sql .= ' AND u.block=0 AND u.requireReset=0';
//        if (JDEBUG) {
//            echo $sql . '<br>';
//        }
        return $this->toolsHelper->getValue($sql);
    }

    private function createRecipent($mailshot_id, $user_id) {
        if ($mailshot_id == 0) {
            Factory::getApplication()->enqueueMessage('Recipient ' . $user_id . ', mailshot id =0', 'comment');
            return false;
        }
        if ($this->user_id == 0) {
            Factory::getApplication()->enqueueMessage("You are not logged in", 'error');
            return false;
        }
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $jinput = Factory::getApplication()->input;
        $ip_address = $jinput->server->get('REMOTE_ADDR');
        $sql = 'SELECT email FROM #__users WHERE id=' . $user_id;
        $email = $this->toolsHelper->getValue($sql);
        $columns = array('mailshot_id', 'user_id', 'email', 'ip_address', 'created_by');

        $values = array($db->quote($mailshot_id),
            $db->quote($user_id),
            $db->quote($email),
            $db->quote($ip_address),
            $db->quote($this->user_id));
//        $date = Factory::getDate();

        $query = $db->getQuery(true);
// Prepare the insert query.
        $query
                ->insert($db->quoteName('#__ra_mail_recipients'))
                ->columns($db->quoteName($columns))
                ->values(implode(',', $values));

// Set the query using our newly populated query object and execute it.
        $db->setQuery($query);
        $db->execute();
        $id = $db->insertid();
        if ($id == 0) {
            return 0;
        }
        return 1;
    }

    /*
     * Tokens embedded in links sent by email, so that a User can act on a
     * subscription without logging on. They are created and validated by
     * com_ra_tools TokenHelper, which encrypts and authenticates them with the
     * site's secret key, so they cannot be read, altered or forged.
     *
     * The token carries the subscription id, the id of the subscriber and a
     * function code. MailMan uses function codes TOKEN_FUNCTION_PREFIX . $mode,
     * so a token issued by another component (e.g. an Events booking) is rejected.
     *
     * Modes: 0 Unsubscribe, 1 Subscribe, 2 Cancel, 3 Renew, 4 Cancel all, 5 Renew all
     */
    const TOKEN_FUNCTION_PREFIX = '3';
    // Until this date (UTC), tokens in emails sent before the change to TokenHelper are still accepted
    const LEGACY_TOKEN_CUTOFF = '2027-02-01 00:00:00';

    /*
     * Number of days a link of the given mode remains valid, from the component options:
     * validity_unsubscribe for mode 0, validity_subscription for all other modes
     */
    public function tokenValidityDays($mode) {
        $params = ComponentHelper::getParams('com_ra_mailman');
        $name = ((int) $mode === 0) ? 'validity_unsubscribe' : 'validity_subscription';
        $days = (int) $params->get($name, 28);
        return ($days > 0) ? $days : 28;
    }

    /*
     * Returns an object with subscription_id, user_id, mode, num_days
     * (days since the token was issued) and legacy, or false if the token is not valid.
     * If the token is genuine but has expired, returns false with $this->message set.
     * The caller must check that user_id is the owner of the subscription,
     * unless legacy is true (old-style tokens do not carry a user_id, so it is zero).
     */
    public function decodeToken($token) {
        $this->message = '';
        $tokenHelper = new TokenHelper;
        $details = $tokenHelper->decodeToken($token);
        if ($details === false) {
            if (time() < strtotime(self::LEGACY_TOKEN_CUTOFF . ' UTC')) {
                return $this->decodeLegacyToken($token);
            }
            return false;
        }
        $function_code = (string) $details->function_code;
        if (substr($function_code, 0, 1) !== self::TOKEN_FUNCTION_PREFIX) {
            return false;
        }
        $mode = (int) substr($function_code, 1, 1);
        if ($mode > 5 || $details->reference_id < 1 || $details->user_id < 1) {
            return false;
        }
        $result = new \stdClass;
        $result->subscription_id = (int) $details->reference_id;
        $result->user_id = (int) $details->user_id;
        $result->mode = $mode;
        $result->num_days = (int) $details->num_days;
        $result->legacy = false;
        $validity = $this->tokenValidityDays($mode);
        if ($result->num_days >= $validity) {
            $this->message = 'Sorry, this link has expired (links are valid for ' . $validity . ' days)';
            return false;
        }
        return $result;
    }

    /*
     * Decodes a token generated by the old function encode (replaced December 2026), which was
     * obfuscated rather than encrypted. Only used until LEGACY_TOKEN_CUTOFF.
     *
     * The token was built from a six digit random number, the mode, a two digit length,
     * then 7 times the subscription_id. Each digit was then increased by 6 and written in
     * hexadecimal, the string reversed, and "M" appended.
     *
     * Returns the same object as decodeToken (with user_id zero and legacy true), or false.
     */
    private function decodeLegacyToken($token) {
        if (!is_string($token) || !preg_match('/^[6-9a-f]{10,}M$/', $token)) {
            return false;
        }
        $hex = strrev(substr($token, 0, -1));
        $digits = '';
        for ($i = 0; $i < strlen($hex); $i++) {
            $digits .= (string) (hexdec($hex[$i]) - 6);
        }
        $mode = (int) substr($digits, 6, 1);
        $length = (int) substr($digits, 7, 2);
        $sub7 = substr($digits, 9);
        if ($mode > 5 || $length < 1 || strlen($sub7) !== $length || ((int) $sub7) % 7 !== 0) {
            return false;
        }
        $subscription_id = intdiv((int) $sub7, 7);
        if ($subscription_id < 1) {
            return false;
        }
        $result = new \stdClass;
        $result->subscription_id = $subscription_id;
        $result->user_id = 0;
        $result->mode = $mode;
        $result->num_days = 0;
        $result->legacy = true;
        $this->toolsHelper->createLog('RA Mailman', '19', $subscription_id, 'Legacy token accepted, mode ' . $mode);
        return $result;
    }

    /*
     * $subscription_id points to the record in ra_mail_subscriptions,
     * $user_id is the owner of that subscription (never the current user,
     * since tokens are usually generated by a batch job or an administrator).
     * Returns the token, or false if it could not be generated.
     */
    public function encodeToken($subscription_id, $mode, $user_id) {
        $subscription_id = (int) $subscription_id;
        $user_id = (int) $user_id;
        $mode = (int) $mode;
        if ($subscription_id < 1 || $user_id < 1 || $mode < 0 || $mode > 5) {
            $this->message = 'Invalid parameters for token: subscription ' . $subscription_id
                    . ', user ' . $user_id . ', mode ' . $mode;
            return false;
        }
        $tokenHelper = new TokenHelper;
        $token = $tokenHelper->encodeToken($user_id, self::TOKEN_FUNCTION_PREFIX . $mode, $subscription_id);
        if ($token === false) {
            $this->message = 'Unable to generate token: ' . $tokenHelper->error;
            $this->toolsHelper->createLog('RA Mailman', '19', $subscription_id, $this->message);
        }
        return $token;
    }

    private function generateInvitation($event_id, $user_id) {
//     Invoked from sendDraft. sendEmails() inlines the same logic separately since it
//     already has $setup in scope there.
        $setup = $this->getEmailSetup();
        if ($setup === false) {
            return '';
        }
        // buildMessage() also instantiates this when its own event_id check passes, but
        // that's a separate, independent query result - don't rely on it having run, or
        // having agreed. A null bookingHelper here is a fatal "call to member function on
        // null", not a silently-skipped block.
        if (is_null($this->bookingHelper)) {
            $this->bookingHelper = new BookingHelper;
        }
        $message = '<div style="background: ' . $setup->colour_body;
        $message .= '; padding-top: 10px; ">';
        $message .= $this->bookingHelper->generateInvitation($event_id, $user_id);
        $message .= '</div>';
        return $message;
    }

    public function getDefaultGroup() {
        /*
         * Returns the default group for the current User, which is used to determine which mailing lists they can see
         * If the full version is running, this is set to 'N' and all users see all lists
         * If the sub-set is running, this is set to the home group of the user, which is stored in the profile record
         */
//        if ($this->batch_mode) {
//            return 'N';
//        }
        $user = $this->app->getSession()->get('user');
        $context = 'com_ra_mailman.default_group.';

        // RA Members reports may temporarily override the normal home-group
        // scope. Keep this state separate from MailMan's own scope.
        if ($this->app->input->getCmd('option') === 'com_ra_members') {
            $override = strtoupper(trim((string) $this->app->getUserState('com_ra_members.reports.group', '')));
            if ($override === 'N' || preg_match('/^[A-Z0-9]{4}$/', $override)) {
                return $override;
            }
        }

        $default_group = $this->app->getUserState($context, '');
        if ($default_group == '') {
            $params = ComponentHelper::getParams('com_ra_mailman');
            $full_version = $params->get('full_version', 'N');
            if ($full_version == 'Y') {
                return 'N';
            } else {
                // Get home group from profile record
                $sql = 'SELECT home_group FROM #__ra_profiles WHERE id=' . $user->id;
                $group = $this->toolsHelper->getValue($sql);
                if (is_null($group)) {
                    return false;
                    Factory::getApplication()->enqueueMessage('Can\'t find User record ' . $sql, 'error');
                    //                   throw new Exception('Can\'t find User record', 404);
                }
                $this->app->setUserState($context, $group);
                return $group;
            }
        }
    }

    public function getDescription($list_id) {
        if ($list_id == 0) {
            return 'No description for list 0';
        }
        $sql = 'SELECT group_code, name, record_type, state FROM `#__ra_mail_lists` WHERE id=' . $list_id;
        $row = $this->toolsHelper->getItem($sql);
        if (is_null($row)) {
            return false;
        } else {
            $description = $row->group_code . ' ' . $row->name . ' ';
            if ($row->state == 0) {
                $description .= '(Inactive)';
            } else {
                if ($row->record_type == 'O') {
                    $description .= '(Open)';
                } else {
                    $description .= '(Closed)';
                }
            }
            return $description;
        }
    }

    public function getEmailSetup() {
        $params = ComponentHelper::getParams('com_ra_mailman');
        // as at 23/10/26, Logo height/width/ come from com_ra_tools component
        // but should come from the organisation table
        // website also comes from com_ra_tools (MailMan no longer has its own)
        $toolsParams = ComponentHelper::getParams('com_ra_tools');

        $setup = (object) [

                    'logo_file' => $toolsParams->get('logo', ''),
                    'logo_align' => $toolsParams->get('logo_align', 'right'),
                    'height' => $toolsParams->get('height', 90),
                    'width' => $toolsParams->get('width', 90),

                    'website' => $toolsParams->get('website', ''),
                    'email_header' => $params->get('email_header', ''),
                    'system_footer' => $params->get('email_footer', ''),
                    'colour_header' => $params->get('colour_header', 'rgba(20, 141, 168, 0.5)'),
                    'colour_body' => $params->get('colour_body', 'rgba(20, 141, 168, 0.5)'),
                    'colour_footer' => $params->get('colour_footer', 'rgba(20, 141, 168, 0.8)'),

                    'setup_source' => 'Component configuration',
                    'setup_code' => '',
        ];

        /*
        Normally, customisation details are taken directly from RA Tools (logo) and RA Mailman (everything else)

        However, if multiple groups are being served by the same website, customisation details are taken
        from the organisation table instead. Note that if values are not present in the table,
        the component configuration serves as the default.         
        */
        // See if we are running "full version" {single group:) or
        // if there are multiple groups

        $params = ComponentHelper::getParams('com_ra_mailman');
        $full_version = $params->get('full_version', 'N');
        if ($full_version == 'Y') {
            return $setup;
        }

        // using the group code from the mailing list, get details from the Organisations table
        $sql = 'SELECT code, name, website, email_header, colour_header, colour_body, colour_footer, ';
        $sql .= 'logo, logo_align ';
        // Logo height and width should be added to the Organisation table
        // $sql .= 'logo, logo_align, height, width ';
        $sql .= 'FROM #__ra_organisations ';
        $sql .= 'WHERE code=' . $this->db->quote($code);
        $item = $this->toolsHelper->getItem($sql);

        if (is_null($item)) {
            if ($this->batch_mode) {
                $message = 'Email setup not found for code ' . $code . ' - using component defaults';
                $this->messages[] = $message;
                return $setup;
            } else {
                Factory::getApplication()->enqueueMessage('Email setup not found for code ' . $code, 'error');
                return false;
            }
        }

        $setup->setup_source = 'Organisation table';
        $setup->setup_code = $item->code;
        // website is deliberately NOT overridden from the organisation record here -
        // mailshot links (event invitations, un-subscribe) must always point back to
        // the site actually sending the email, regardless of which group's list the
        // mailshot belongs to. Only the group's own branding (logo/colours/header
        // text) is per-group; the domain is always this installation's own.
        if (!empty($item->email_header)) {
            $setup->email_header = $item->email_header;
        }
        if (!empty($item->logo)) {
            $setup->logo_file = $item->logo;
        }
        if (!empty($item->logo_align)) {
            $setup->logo_align = $item->logo_align;
        }
//        if (!empty($item->height)) {
//            $setup->height = $item->height;
//        }
//        if (!empty($item->width)) {
//            $setup->width = $item->width;
//        }
        if (!empty($item->colour_body)) {
            $setup->colour_body = $item->colour_body;
        }
        if (!empty($item->colour_header)) {
            $setup->colour_header = $item->colour_header;
        }
        if (!empty($item->colour_body)) {
            $setup->colour_body = $item->colour_body;
        }
        if (!empty($item->colour_footer)) {
            $setup->colour_footer = $item->colour_footer;
        }

        return $setup;
    }

    public function getHome_group() {
// Returns the home group of the current User
        if ($this->user_id == 0) {
            Factory::getApplication()->enqueueMessage("You are not logged in", 'error');
            return false;
        }
        $sql = 'SELECT home_group FROM #__ra_profiles WHERE id=' . $user_id;
        return $this->toolsHelper->getValue($sql);
    }

    private function getLogoPath($logo_file) {
        if (empty($logo_file)) {
            return '';
        }

        $logo_file = trim($logo_file);
        // Joomla's media field type stores extra metadata after a '#' (e.g.
        // "#joomlaImage://local-images/...?width=...&height=...") - strip it to get
        // the real relative file path.
        $logo_file = strtok($logo_file, '#');

        if (strpos($logo_file, '/images/') === 0) {
            return $logo_file;
        }

        if (strpos($logo_file, 'images/') === 0) {
            return '/' . $logo_file;
        }

        return '/images/com_ra_mailman/' . ltrim($logo_file, '/');
    }

    private function encodeImageAsDataUri($path) {
        $mime = @getimagesize($path)['mime'] ?? null;
        if (!$mime) {
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $mime = ['png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'][$ext] ?? 'image/jpeg';
        }
        return 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($path));
    }

    private function resizeAndEncodeImageAsDataUri($path, $targetWidth, $targetHeight) {
        // Some mail clients render inline base64 images at their real pixel size and
        // ignore both CSS and HTML width/height attributes entirely (confirmed with
        // Spark Mail on a large logo file) - resizing the actual image data before
        // encoding makes the configured size stick everywhere, not just clients that
        // honour sizing hints.
        $targetWidth = max(1, (int) $targetWidth);
        $targetHeight = max(1, (int) $targetHeight);

        if (!function_exists('imagecreatetruecolor')) {
            return $this->encodeImageAsDataUri($path);
        }

        $info = @getimagesize($path);
        if ($info === false) {
            return $this->encodeImageAsDataUri($path);
        }
        [$sourceWidth, $sourceHeight, $type] = $info;

        $source = null;
        switch ($type) {
            case IMAGETYPE_JPEG:
                $source = @imagecreatefromjpeg($path);
                break;
            case IMAGETYPE_PNG:
                $source = @imagecreatefrompng($path);
                break;
            case IMAGETYPE_GIF:
                $source = @imagecreatefromgif($path);
                break;
            case IMAGETYPE_WEBP:
                if (function_exists('imagecreatefromwebp')) {
                    $source = @imagecreatefromwebp($path);
                }
                break;
        }
        if (!$source) {
            return $this->encodeImageAsDataUri($path);
        }

        $resized = imagecreatetruecolor($targetWidth, $targetHeight);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagecopyresampled($resized, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $sourceWidth, $sourceHeight);
        imagedestroy($source);

        ob_start();
        imagepng($resized);
        $data = ob_get_clean();
        imagedestroy($resized);

        return 'data:image/png;base64,' . base64_encode($data);
    }

    private function embedBodyImages($html) {
        // Images pasted/inserted into the mailshot's rich-text editor are stored as relative
        // <img src="images/..."> references, which the API mail path (SmtpHelper) cannot resolve
        // or attach - inline them as base64 so they survive both send paths.
        return preg_replace_callback('/(<img\b[^>]*\bsrc=)(["\'])([^"\']+)(\2)/i', function ($matches) {
            $src = trim($matches[3]);
            if ($src === '' || preg_match('#^(?:data:|https?://|cid:)#i', $src)) {
                return $matches[0];
            }
            // rawurldecode: the editor URL-encodes the src (e.g. spaces as %20), but the
            // filesystem path needs the decoded filename to match the actual file on disk.
            $relative = rawurldecode(ltrim((string) parse_url($src, PHP_URL_PATH), '/'));
            $path = JPATH_ROOT . '/' . $relative;
            if (strpos($relative, '..') !== false || !file_exists($path)) {
                return $matches[0];
            }
            return $matches[1] . $matches[2] . $this->encodeImageAsDataUri($path) . $matches[4];
        }, $html);
    }

    public function getOwner_id($list_id) {
        $sql = 'SELECT owner_id FROM `#__ra_mail_lists` WHERE id=' . (INT) $list_id;
        $row = $this->toolsHelper->getItem($sql);
        if (is_null($row)) {
            return 0;
        } else {
            return $row->owner_id;
        }
    }

    public function getSubscription($list_id, $user_id) {
// Returns the record in the subscription table for the given
// list_id and user_id
        $sql = "SELECT s.id, s.record_type, m.name as 'Method', s.state, ma.name as Access ";
        $sql .= "FROM #__ra_mail_subscriptions  AS s ";
        $sql .= "LEFT JOIN  #__ra_mail_methods as m ON m.id = s.method_id ";
        $sql .= 'LEFT JOIN `#__ra_mail_access` AS `ma` ON ma.id = s.record_type ';
        $sql .= 'WHERE s.list_id=' . (INT) $list_id;
        $sql .= ' AND s.user_id=' . $user_id;
        $row = $this->toolsHelper->getItem($sql);
//        echo $sql . '<br>';
        if (is_null($row)) {
            return false;
        } else {
            return $row;
        }
    }

    public function getSubscribers($mailshot_id, $restart = 'N') {
//        $this->message .= 'getSubscribers mailshot_id=' . $mailshot_id . ', ';
// returns an array of users currently subscribed to the given list
        if ($mailshot_id == '') {
            echo 'Mailshot id is blank<br>';
            Factory::getApplication()->enqueueMessage('Mailshot id is blank', 'error');
            return;
        }
        $sql = "SELECT s.id AS subscription_id, l.id AS list_id, ";
//      $sql .= "u.name AS 'User', ";
        $sql .= "u.id as user_id, u.email AS 'email' ";
        $sql .= 'FROM #__ra_mail_shots AS m ';
        $sql .= 'INNER JOIN `#__ra_mail_lists` AS l ON l.id = m.mail_list_id ';
        $sql .= 'INNER JOIN #__ra_mail_subscriptions AS s ON s.list_id = l.id ';
        $sql .= 'INNER JOIN #__users AS u ON u.id = s.user_id ';
        if ($restart == 'N') {
            $sql .= 'WHERE ';
        } else {
            $sql .= 'LEFT JOIN #__ra_mail_recipients AS mr ON mr.mailshot_id =m.id ';
            $sql .= 'AND u.id = mr.user_id ';
            $sql .= 'WHERE mr.id IS NULL ';
            $sql .= 'AND ';
        }
        $sql .= 'm.id=' . $mailshot_id;

        $sql .= ' AND s.state=1';
        $sql .= ' AND u.block=0 AND u.requireReset=0';
        $sql .= ' ORDER BY u.email';

//        echo $sql;
//        $this->toolsHelper->showSql($sql);
//        die;
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true);
        $db->setQuery($sql);
        $db->execute();
        $rows = $db->loadObjectList();
        return $rows;
    }

    public function isAuthor($list_id) {
// check that the current user is either:
//   - owner of the list, or
//   - included in the list of Subscriptions, record type = 2
//   - subscribed, and the list is a "Chat list"
//
        if ($this->getOwner_id($list_id) == $this->user_id) {
            return true;
        }
        if ($this->user_id == 0) {
//            echo 'User_id =0<br>';
            return false;
        }
//      If a chat list, all subscribers are allowed to send
        if ($this->isChatlist($list_id) == 1) {
            if ($this->isSubscriber($list_id, $this->user_id) != '') {
                return true;
            }
        }

//     Get the list of all Authors for this list
        $sql = 'SELECT user_id FROM #__ra_mail_subscriptions '
                . 'WHERE list_id=' . $list_id
                . ' AND record_type=2'
                . ' AND state=1';
        $this->db->setQuery($sql);
        $this->db->execute();
        $authors = $this->db->loadObjectList();
//        if (JDEBUG) {
//            print_r($authors);
//        }
        foreach ($authors as $author) {
            if ($this->user_id == $author->user_id) {
                return true;
            }
        }
        return false;
    }

    public function isChatlist($list_id) {
// check that the current list is a chat_list, where all members can send emails
// it will return (as integer) 0 or 1
        $sql = 'SELECT chat_list FROM `#__ra_mail_lists` ';
        $sql .= 'WHERE id = ' . $list_id;
        return $this->toolsHelper->getValue($sql);
    }

    public function isSubscriber($list_id, $user_id) {
// check if the given user is a Subscriber, and if so
// what method was used to enrol them
//
//      Get the list of all Active subscribers for this list
        $sql = 'SELECT s.method_id, s.record_type, m.name  as "Method" '
                . 'FROM #__ra_mail_subscriptions AS s '
                . 'INNER JOIN #__ra_mail_methods as m ON m.id = s.method_id '
                . 'INNER JOIN #__users as u ON u.id = s.user_id '
                . 'WHERE s.list_id=' . $list_id
                . ' AND s.user_id=' . $user_id
                . ' AND s.state=1'
                . ' AND u.block=0';
        $this->db->setQuery($sql);
        $this->db->execute();
        $subscriber = $this->db->loadObject();
        if (is_null($subscriber)) {
            return '';
        }
//       return $subscriber->Method;
        switch ($subscriber->method_id) {
            case 1: return $subscriber->Method;   // Self Registered
            case 2:                               // Administrator
                $role = $subscriber->Method . ' (';
                if ($subscriber->record_type == 2) {
                    return $role . 'Author)';
                } else {
                    return $role . 'Subscriber)';
                }
            case 3: return $subscriber->Method;   // Corporate feed
            case 4: return $subscriber->Method;   // Mailchimp
            case 5: return $subscriber->Method;   // CSV
            case 6: return $subscriber->Method;   // Email
            default: return $subscriber->method_id;
        }

        return false;
    }

    public function lastMailshot($list_id) {
        // returns an object with details of the most recent mailshot for the given list
        $result = new CMSObject;
        $query = $this->db->getQuery(true);
        $query->select('mail_list_id,id, date_sent,processing_started,send_after,is_scheduled,attachment');
        $query->from($this->db->qn('#__ra_mail_shots'));
        $query->where('mail_list_id=' . $list_id);
        $query->order('id DESC');
        $query->setLimit('1');
        $this->db->setQuery($query);
        $this->db->execute();
        $item = $this->db->loadObject();
        if (is_null($item)) {
            $this->message .= 'Helper/lastMailshot: mail_list_id=' . $list_id . ' not found';
            $result->set('mail_list_id', 0);
            $result->set('id', 0);
            $result->set('date_sent', NULL);
            $result->set('processing_started', NULL);
            $result->set('send_after', NULL);
            $result->set('is_scheduled', 0);
            $result->set('date', '');
            $result->set('attachment', '');
        } else {
//          A record has been found for this list
            $result->set('mail_list_id', $item->mail_list_id);
            $result->set('id', $item->id);
            $result->set('date_sent', $item->date_sent);
            $result->set('processing_started', $item->processing_started);
            $result->set('send_after', $item->send_after);
            $result->set('is_scheduled', (int) $item->is_scheduled);
            if (is_null($item->date_sent)) {
                if (is_null($item->processing_started)) {
                    // Mailshot is present, but not yet sent
                    //  Need to find the penultimate mailshot
                    $result->set('date', $this->lastSent($list_id));
                } else {
                    $result->set('date', 'Started ' . HTMLHelper::_('date', $item->processing_started, 'G:H:i d M Y'));
                }
            } else {

                $result->set('date', HTMLHelper::_('date', $item->date_sent, 'd M Y'));
            }
            $result->set('attachment', $item->attachment);
            $this->message .= 'id=' . $item->id . ', ' . $item->date_sent . ', ' . $item->processing_started;
        }
        return $result;
    }

    private function lastSent($list_id) {
// Called internally from lastMailshot if a mailshot exists that has not yet been sent
// returns the date the most recent mailshot
        $query = $this->db->getQuery(true);
        $query->select('id, processing_started, date_sent');
        $query->from($this->db->qn('#__ra_mail_shots'));
        $query->order('processing_started DESC');
        $query->setLimit('2');
        $query->where('mail_list_id=' . (INT) $list_id);
        $this->db->setQuery($query);
        $this->db->execute();
        $rows = $this->db->loadObjectList();

        if (count($rows) == 0) {
            $this->message .= 'No records found';
            return '';
        } else {
            // one or more mailshots have previously been sent
            foreach ($rows as $row) {
                if (!is_null($row->processing_started)) {
                    if (is_null($row->date_sent)) {
                        // Sending has started, has not been completed
                        return 'Started ' . HTMLHelper::_('date', $row->processing_started, 'G:H:i d M Y');
                    } else {
                        $this->message .= $row->date_sent;
                        return HTMLHelper::_('date', $row->date_sent, 'd M Y');
                    }
                }
            }
        }
        return '';
    }

    public function loadUsers($code) {
        // Invoked from plg_ra_mailman_userload to find the users to be loaded for the given code
        $this->messages = [];
        $this->messages[] = 'No records for ' . $code;
    }

    public function lookupList($list_id) {
        $sql = 'SELECT name FROM #__ra_mail_lists ';
        $sql .= 'WHERE id = ' . $list_id;
        return $this->toolsHelper->getValue($sql);
    }

    function lookupMember($membershipNumber) {
        return $this->toolsHelper->getValue("SELECT preferred_name FROM #__ra_profiles WHERE membershipNumber=" . (INT) $membershipNumber);
    }

    public function lookupOwner($list_id) {
        // returns details about the owner of the given list
        $sql = 'SELECT u.name, u.email, p.preferred_name ';
        $sql .= 'FROM #__ra_mail_lists AS l ';
        $sql .= 'LEFT JOIN `#__ra_profiles` AS p ON p.id = l.owner_id ';
        $sql .= 'LEFT JOIN `#__users` AS u ON u.id = l.owner_id ';
        $sql .= 'WHERE l.id = ' . $list_id;
        $item = $this->toolsHelper->getItem($sql);
        return $item;
    }

    public function lookupUser($user_id) {
        $sql = 'SELECT preferred_name FROM #__ra_profiles ';
        $sql .= 'WHERE id = ' . $user_id;
        return $this->toolsHelper->getValue($sql);
    }

    public function mailshotDetails($list_id, $user_id) {
        // Finds details for mailshots sent
        $details = '';
        $sql = 'SELECT m.date_sent, m.title ';
        $sql .= 'FROM #__ra_mail_shots AS m ';
        $sql .= 'INNER JOIN #__ra_mail_recipients AS r ON r.mailshot_id  = m.id ';
        $sql .= ' WHERE m.date_sent IS NOT NULL ';
        $sql .= 'AND m.mail_list_id=' . $list_id . ' ';
        $sql .= 'AND r.user_id=' . $user_id . ' ';
        $sql .= 'GROUP BY m.date_sent, m.title ';
        $sql .= 'ORDER BY m.date_sent DESC ';
        $sql .= 'LIMIT 6';
        //       echo $sql . '<br>';
        $mailshots = $this->toolsHelper->getRows($sql);
        if ($this->toolsHelper->rows > 0) {
            $details .= 'Mailshots for ' . $this->lookupList($list_id) . ':<br>';
            $details .= '<ul>';
            foreach ($mailshots as $mailshot) {
                $pretty_date = HTMLHelper::_('date', $mailshot->date_sent, 'd-M-Y H:i');
                $details .= '<li>' . $pretty_date . ': <b>' . $mailshot->title . '</b></li>';
            }
            $details .= '</ul>';
        } else {
            $details .= 'No mailshots for ' . $this->lookupList($list_id) . '<br>';
        }
        return $details;
    }

    public function resubscribe($subscription_id) {
        /*
         * Invoked from view Subscriptions
         */

        $sql = 'SELECT state, list_id, record_type, user_id FROM #__ra_mail_subscriptions ';
        $sql .= 'WHERE id=' . $subscription_id;
        $item = $this->toolsHelper->getItem($sql);
        if ($item->state == 0) {
            $this->subscribe($item->list_id, $item->user_id, $item->record_type, 2, true);
        } else {
            $this->unsubscribe($item->list_id, $item->user_id, 2);
        }
    }

    public function send($mailshot_id, $total) {
        // Every send is queued and delayed by SEND_DELAY_MINUTES, whatever the list size,
        // so the sender has a real window to cancel a mistaken send before anything goes out.
        $this->messages = [];

        // Find the list id
        $sql = 'SELECT ms.mail_list_id FROM #__ra_mail_shots AS ms ';
        $sql .= 'WHERE ms.id=' . $mailshot_id;
        $mail_list_id = $this->toolsHelper->getValue($sql);

        $sql = 'UPDATE #__ra_mail_shots SET send_after=DATE_ADD(NOW(), INTERVAL ' . self::SEND_DELAY_MINUTES . ' MINUTE), is_scheduled=0, cancelled=0 ';
        $sql .= 'WHERE id=' . $mailshot_id;
        $this->toolsHelper->executeCommand($sql);

        $this->updateOutstanding($mail_list_id, $total);

        $mailshot_send_message = ComponentHelper::getParams('com_ra_mailman')->get('mailshot_send_message', 'Send queued - will go out in ' . self::SEND_DELAY_MINUTES . ' minutes unless cancelled');
        Factory::getApplication()->enqueueMessage($mailshot_send_message, 'info');
    }

    /**
     * Queue a mailshot to go out at a specific future date/time chosen by the user,
     * instead of the default SEND_DELAY_MINUTES-from-now used by send().
     *
     * $send_at is a "Y-m-d H:i" / "Y-m-d\TH:i" (datetime-local input) string, interpreted
     * as-is by MySQL - it is never passed through PHP date handling, to avoid the same
     * timezone mismatch that affected the send_after comparison in sendEmails().
     */
    public function scheduleSend($mailshot_id, $total, $send_at) {
        $this->messages = [];

        $normalised = str_replace('T', ' ', trim((string) $send_at));
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $normalised)) {
            Factory::getApplication()->enqueueMessage('Please choose a valid date and time to schedule the send', 'error');
            return false;
        }

        // Compared in SQL (against the DB's own NOW()) rather than PHP, to avoid the same
        // timezone mismatch that affected the send_after gate in sendEmails().
        $sql = 'SELECT (' . $this->db->quote($normalised) . ' > NOW())';
        if (!$this->toolsHelper->getValue($sql)) {
            Factory::getApplication()->enqueueMessage('Please choose a future date and time to schedule the send', 'error');
            return false;
        }

        // Find the list id
        $sql = 'SELECT ms.mail_list_id FROM #__ra_mail_shots AS ms ';
        $sql .= 'WHERE ms.id=' . (int) $mailshot_id;
        $mail_list_id = $this->toolsHelper->getValue($sql);

        $sql = 'UPDATE #__ra_mail_shots SET send_after=' . $this->db->quote($normalised) . ', is_scheduled=1, cancelled=0 ';
        $sql .= 'WHERE id=' . (int) $mailshot_id;
        $this->toolsHelper->executeCommand($sql);

        $this->updateOutstanding($mail_list_id, $total);

        Factory::getApplication()->enqueueMessage('Mailshot scheduled to send at ' . $normalised, 'info');
        return true;
    }

    public function sendDraft($mailshot_id, $selfOnly = false) {

        $user = Factory::getApplication()->getSession()->get('user');

        $this->messages = $this->messages ?? [];
        $this->attachments = [];

//      Find the email address of the list's owner, the event_id (if any), and the list's
//      own group_code - needed before getEmailSetup() so the branding (logo/colours/
//      header) used matches the mailshot's actual list rather than whichever group the
//      current admin's own profile happens to default to.
        $sql = 'SELECT contact.email AS reply_to, ms.event_id, l.group_code, u.email FROM #__ra_mail_shots AS ms ';
        $sql .= 'INNER JOIN `#__ra_mail_lists` AS l ON l.id = ms.mail_list_id ';
        $sql .= 'INNER JOIN #__users AS u ON u.id = l.owner_id ';
        $sql .= 'LEFT JOIN #__users AS contact ON contact.id = ms.contact_id ';
        $sql .= 'WHERE ms.id=' . $mailshot_id;
        $item = $this->toolsHelper->getItem($sql);
        if (empty($item) || !isset($item->email)) {
            $this->messages[] = 'Unable to load mailshot ' . $mailshot_id . ' for draft send';
            return false;
        }
        $owner_email = $item->email;

        // getEmailSetup() only resolves the mailshot's own list-specific organisation
        // branding when batch_mode is set - otherwise it falls back to the current
        // admin's own default group, unrelated to which list this mailshot belongs to.
        $this->batch_mode = true;
        $this->config_group = $item->group_code;

        $setup = $this->getEmailSetup();
        if ($setup === false) {
            $this->messages[] = 'Email setup not found';
            return false;
        }
        // Find the reference point for the un-subscribe link
        $website_base = rtrim($setup->website, '/') . '/';

        // Compile the final message from its components
        $mailshot_body = $this->buildMessage($mailshot_id);
        if ($mailshot_body === false) {
            $this->messages[] = $this->message ?? 'Unable to build mailshot body';
            return false;
        }
        if ($item->event_id > 0) {
            $mailshot_body .= $this->generateInvitation($item->event_id, $user->id);
        }
//      Find the email address of the current user
        $user_email = $user->email;

        $reply_to = (is_null($item->reply_to) || $item->reply_to == '') ? $item->email : $item->reply_to;
        $title = 'DRAFT MESSAGE: ' . $this->email_title;
        $attachmentNote = (count($this->attachments) == 0) ? '(no attachment)' : ('(' . count($this->attachments) . ' attachment(s))');

        // buildMessage() deliberately excludes the footer (list footer + system_footer
        // text) - sendEmails() appends it per-recipient along with a personalised
        // un-subscribe link. A draft send has no real subscriber/token to build that
        // link for, so the footer text is shown without it.
        $full_message = $mailshot_body . '</div>' . $this->footer . '</div></body></html>';

        $count = 0;
        // Send message to the editor of the message
        if ($this->toolsHelper->sendEmail($user_email, $reply_to, $title, $full_message, $this->attachments)) {
            $message = 'Draft email sent to ' . $user_email . ' ' . $attachmentNote . ', reply to ' . $reply_to;
            $count++;
        } else {
            $this->message = ' Unable to send Draft "' . $this->email_title . '" to ' . $user_email . ' ';
            $this->messages[] = $this->message;
            return 0;
        }
//      If current user not the list owner, send another copy to the owner, reply_to = author
        if (!$selfOnly && $user_email !== $owner_email) {
            if ($this->toolsHelper->sendEmail($owner_email, $reply_to, $title, $full_message, $this->attachments)) {
                $message .= ', also sent to the owner at ' . $owner_email;
                $count++;
            } else {
                $this->message .= ' Unable to send ' . $title . ' to ' . $owner_email;
                return 0;
            }
        }
        if ($count > 0) {
            $this->message .= ' ' . $count . ' emails sent';
        }

        $this->app->enqueueMessage($message, 'info');
//        die($this->message);
        return true;
    }

    public function sendEmails($mailshot_id, $force = false) { // before version 4.5.1, this was function send
//    This bypasses the check for on-line maximum and is only invoked from send()
//    if the total number of emails to be sent is less than the on-line maximum
//
//   It is also invoked from the batch job, and from task mailshot.send, which in turn is invoked by ForceSend
        $this->messages = $this->messages ?? [];
        $this->attachments = [];

//     Get details of the mailshot, the list and the email address of the list's owner
//     still_queued is evaluated in SQL (against the DB's own NOW()) rather than in PHP,
//     since send_after is written using MySQL's NOW() and comparing it via Factory::getDate()
//     in PHP silently applies a timezone conversion, causing a spurious delay of the server's UTC offset.
        $sql = 'SELECT l.id, l.group_code, u.email, ';
        $sql .= 'ms.processing_started, ms.send_after, ms.date_sent, ms.title, ms.event_id, contact.email AS reply_to, ';
        $sql .= '(ms.send_after IS NOT NULL AND ms.send_after > NOW()) AS still_queued ';
        $sql .= 'FROM #__ra_mail_shots AS ms ';
        $sql .= 'INNER JOIN `#__ra_mail_lists` AS l ON l.id = ms.mail_list_id ';
        $sql .= 'INNER JOIN #__users AS u ON u.id = l.owner_id ';
        $sql .= 'LEFT JOIN #__users AS contact ON contact.id = ms.contact_id ';
        $sql .= 'WHERE ms.id=' . $mailshot_id;
        $item = $this->toolsHelper->getItem($sql);
        if (empty($item) || !isset($item->id)) {
            // A broken/missing column here previously failed silently (getItem() catches the DB
            // exception and returns false) - every property read then yielded null, so every guard
            // below (still_queued, date_sent, processing_started) evaluated as "fresh mailshot" and
            // the whole subscriber list was resent from scratch on every invocation.
            $message = 'MailHelper::sendEmails: Mailshot lookup failed for id=' . $mailshot_id . ' (' . $this->toolsHelper->error . '); send aborted';
            $this->toolsHelper->createLog('RA Mailman', '10', $mailshot_id, $message);
            $this->messages[] = $message;
            $message = 'sql=' . $sql;
            $this->toolsHelper->createLog('RA Mailman', '10', $mailshot_id, $message);
            $this->messages[] = $message;
            return false;
        }
        $message = 'Processing_started=' . $item->processing_started . ', group=' . $item->group_code . ', owner email=' . $item->email;
        if (is_null($item->date_sent)) {
            $message .= ', date_sent is null';
        } else {
            $message .= ', date_sent=' . $item->date_sent;
        }
        $this->toolsHelper->createLog('RA Mailman', '10', $mailshot_id, $message);
        $mail_list_id = $item->id;
        $reply_to = (is_null($item->reply_to) || $item->reply_to == '') ? $item->email : $item->reply_to;

        if (!$force && $item->still_queued) {
            $message = 'Mailshot "' . $item->title . '" is queued until ' . $item->send_after . '; send skipped for now';
            $this->messages[] = $message;
            return false;
        }

        if ($this->hasMailshotDate($item->date_sent)) {
            $this->messages[] = 'Mailshot "' . $item->title . '" is closed and cannot be restarted (' . $item->date_sent . ')';
            $this->updateOutstanding($mail_list_id, 0);
            return 0;
        }
        // Claim the "first send" slot atomically - if two invocations (e.g. an overlapping
        // cron run and a manual send, or two cron runs racing a slow SMTP batch) both read
        // processing_started as NULL, only one UPDATE...WHERE processing_started IS NULL can
        // affect a row. The loser falls through to the restart branch below instead of also
        // sending to every subscriber.
        $claimed = false;
        if (is_null($item->processing_started)) {
            $sql = 'UPDATE #__ra_mail_shots SET processing_started=' . $this->db->quote(Factory::getDate()->toSql());
            $sql .= ' WHERE id=' . (int) $mailshot_id . ' AND processing_started IS NULL';
            $this->db->setQuery($sql);
            $this->db->execute();
            $claimed = $this->db->getAffectedRows() > 0;
            if (!$claimed) {
                // Someone else claimed it a moment ago - re-read so the guards below see it.
                $item->processing_started = $this->toolsHelper->getValue(
                        'SELECT processing_started FROM #__ra_mail_shots WHERE id=' . (int) $mailshot_id
                );
            }
        }

        if (!$claimed && !is_null($item->processing_started)) {
            $processing_started = Factory::getDate($item->processing_started)->toUnix();
            $elapsed = time() - $processing_started;

            if ($this->batch_mode && $elapsed < 3600) {
                $message = 'Mailshot "' . $item->title . '" already started ' . $item->processing_started . '; batch restart skipped';
                $this->toolsHelper->createLog('RA Mailman', '7', 'sendEmails', $message);
                $this->messages[] = $message;
                return false;
            }

            if (!$this->batch_mode && $elapsed < 600) {
                Factory::getApplication()->enqueueMessage('Mailshot "' . $item->title . '" is already being processed. Please wait at least ten minutes before retrying.', 'warning');
                return false;
            }
        }

        if ($this->batch_mode) {
            // Specify the group to be used for configuration details, which will be used when building the message
            $this->config_group = $item->group_code;
        }

        $setup = $this->getEmailSetup();
        if ($setup === false) {
            $this->messages[] = 'Email setup not found';
            return false;
        }
        // Find the reference point for the un-subscribe link
        $website_base = rtrim($setup->website, '/') . '/';

//        if ($website_base == '') {
//            $params = ComponentHelper::getParams('com_ra_mailman');
//            $website_base = rtrim($params->get('website'), '/') . '/';
//        }
// Find the maximumun number of emails to be sent at one time
        $params = ComponentHelper::getParams('com_ra_mailman');
        $max_emails = (int) $params->get('max_emails', 120);

// Compile the final message from its components
        $mailshot_body = $this->buildMessage($mailshot_id);
        if ($mailshot_body === false) {
            $this->messages[] = $this->message;
            return false;
        }


//      Set up maximum time of 10 mins (should be parameter in config
        $max = 10 * 60;
        set_time_limit($max);

        if (is_null($item->processing_started)) {
            $this->messages[] = 'Sending of Mailshot "' . $item->title . '" started at ' . date('d-M-Y H:i:s A');
// Save the status that processing has started
            if (!$this->updateDate($mailshot_id, 'processing_started')) {
                $this->message .= ', Unable to update ProcessingDate';
                return 0;
            }
            $restart = false;
// Store the final composite message on the mailshot record
            if (!$this->storeMessage($mailshot_id, $mailshot_body . 'Un-subscribe')) {
                $this->message .= ', Unable to update final message';
                return 0;
            }
            $subscribers = $this->getSubscribers($mailshot_id);
            $count_subscribers = count($subscribers);
            $this->updateOutstanding($mail_list_id, $count_subscribers);
            if ($count_subscribers == 0) {
                $this->messages[] = 'No subscribers';
            }
        } else {
//          Send had started but not completed
            $message = 'Sending of Mailshot "' . $item->title . '" restarting ' . $item->processing_started;

            $restart = true;
// Only get users who have not yet received their message
            $subscribers = $this->getSubscribers($mailshot_id, 'Y');
            $count_subscribers = count($subscribers);
            $this->updateOutstanding($mail_list_id, $count_subscribers);
            $message .= ', ' . $count_subscribers . ' users outstanding';
            $this->messages[] = $message;
            if (JDEBUG) {
                $this->messages[] = 'Restart mode enabled for mailshot ' . $mailshot_id . '. Only subscribers without a recipient record will be processed.';
            }
        }
        $this->toolsHelper->createLog(
                'RA Mailman',
                '12',
                $mailshot_id,
                'Dispatch loop starting for mailshot "' . $item->title . '": restart=' . ($restart ? 'Y' : 'N') .
                ', subscribers=' . $count_subscribers . ', max_emails=' . $max_emails
        );
        $error_count = 0;
        $attempt_count = 0;
        $sent_count = 0;
        $outstanding = $count_subscribers;
        $current_email = '';
        foreach ($subscribers as $subscriber) {
            try {
//                $attempt_count++;
//                $this->toolsHelper->createLog(
//                        'RA Mailman',
//                        '13',
//                        $mailshot_id,
//                        'Processing ' . $attempt_count . ' of ' . $count_subscribers . ' sending to ' . $subscriber->email//
//                );
                if ($this->isMailshotCancelled($mailshot_id)) {
                    $message = 'Mailshot "' . $item->title . '" was cancelled while dispatch was in progress. Sending stopped.';
                    $this->toolsHelper->createLog('RA Mailman', '27', $mailshot_id, $message);
                    $this->messages[] = $message;
                    return false;
                }

                // Check not already sent an email to this subscriber
                if ($subscriber->email == $current_email) {
                    $message = 'Duplicate message suppressed for ' . $subscriber->email;
                    $this->messages[] = $message;
                    $this->toolsHelper->createLog('RA Mailman', '12', $mailshot_id, $message);
                    continue;
                }

                $message = $mailshot_body;
                $message .= '</div>';
                if ($item->event_id > 0) {
//                     $this->toolsHelper->createLog(
//                            'RA Mailman', '14', $mailshot_id,
//                            'Generating invitation to ' . $item->event_id . ' for user ' . $subscriber->user_id
//                    );
                    $message .= '<div style="background: ' . $setup->colour_body;
                    $message .= '; padding-top: 10px; ">';
                    $message .= $this->bookingHelper->generateInvitation($item->event_id, $subscriber->user_id);
                    $message .= '</div>';
                }

                $current_email = $subscriber->email;
//                $this->toolsHelper->createLog(
//                        'RA Mailman',
//                        '15',
//                        $mailshot_id,
//                        'Encoding ' . $subscriber->subscription_id . ' for event ' . $item->event_id
//                );
                $token = $this->encodeToken($subscriber->subscription_id, 0, $subscriber->user_id);
                if ($token === false) {
                    // Footer text ends "click ", so complete the sentence without a token
                    $link = 'here: ' . $this->toolsHelper->buildLink($website_base . 'index.php?option=com_users&view=login', 'log in')
                            . ' to the website and manage your subscriptions';
                } else {
                    $link = $this->toolsHelper->buildLink($website_base . 'index.php?option=com_ra_mailman&task=mail_lst.processEmail&token=' . $token, 'Un-subscribe');
                }
                $message .= $this->footer . $link . '</div>';
                $message .= '</body></html>';

//                $this->toolsHelper->createLog(
//                        'RA Mailman',
//                        '15',
//                        $mailshot_id,
//                        'Attempt ' . $attempt_count . ' of ' . $count_subscribers . ' sending to ' . $subscriber->email
//                );

                if (!$this->toolsHelper->sendEmail($subscriber->email, $reply_to, $this->email_title, $message, $this->attachments)) {
                    $error_count++;
                    $this->toolsHelper->createLog('RA Mailman', '14', $mailshot_id, 'sendEmail returned false for ' . $subscriber->email);
                    foreach ($this->toolsHelper->getMessages() as $smtpMessage) {
                        $this->messages[] = $smtpMessage;
                    }
                    if (empty($this->toolsHelper->getMessages())) {
                        $this->messages[] = 'Failed to send email to ' . $subscriber->email . '; no recipient record was created.';
                    }
                    continue;
                }

                if (!$this->createRecipent($mailshot_id, $subscriber->user_id)) {
                    $message = 'Email sent to ' . $subscriber->email . ' but recipient record could not be created for user ' . $subscriber->user_id;
                    $this->toolsHelper->createLog('RA Mailman', '15', $mailshot_id, $message);
                    $this->messages[] = $message;
                }

                $sent_count++;
                $outstanding--;
                if ($restart && JDEBUG) {
                    $this->messages[] = 'Restart ' . $sent_count . ': ' . $subscriber->email . ' (' . $outstanding . ' still outstanding after this send)';
                }
                if ($outstanding % 10 == 0 || $outstanding == 0) {
                    $this->updateOutstanding($mail_list_id, $outstanding);
                }
     //           $this->toolsHelper->createLog('RA Mailman', '16', $mailshot_id, 'Recipient recorded for ' . $subscriber->email . ', outstanding=' . $outstanding);

                if ($sent_count >= $max_emails) {
                    $this->toolsHelper->createLog('RA Mailman', '17', $mailshot_id, 'Dispatch paused after reaching max_emails=' . $max_emails);
                    break;
                }
            } catch (\Throwable $exception) {
                $message = 'Mailshot "' . $item->title . '" failed while processing ' . $subscriber->email . ': ' . $exception->getMessage();
                $this->toolsHelper->createLog('RA Mailman', '18', $mailshot_id, $message);
                $this->messages[] = $message;
                return false;
            }
        }
        // We have processed the batch of emails, so update the outstanding count, and update the date_sent
        if ($error_count > 0) {
            $this->message .= ' ' . $error_count . ' Errors';
            $this->messages[] = 'Dispatch ended with ' . $error_count . ' failed sends; batch job returned false.';
        }
        $this->updateOutstanding($mail_list_id, $outstanding);
        $this->toolsHelper->createLog('RA Mailman', '18', $mailshot_id, 'Dispatch loop finished: sent=' . $sent_count . ', errors=' . $error_count . ', outstanding=' . $outstanding);
        $this->messages[] = ' Mailshot ' . $this->email_title . ' sent to ' . $sent_count . ' users ';
        if ($outstanding == 0) {
            // Attempt to update has failed
            if (!$this->updateDate($mailshot_id, 'date_sent')) {
                $this->messages[] = ', Unable to update DateSent';
                return false;
            }
        } else {
            $this->messages[] = $outstanding . ' messages still outstanding';
        }
//        die('End of sendEmails, ' . count($this->messages) . ' messages');
        return $error_count === 0;
    }

    public function hasMailshotDate($value) {
        if (is_null($value)) {
            return false;
        }

        $value = trim((string) $value);

        if ($value === '' || $value === '0' || strtolower($value) === 'null') {
            return false;
        }

        if (strpos($value, '0000-00-00') === 0 || strpos($value, '1970-01-01') === 0) {
            return false;
        }

        return true;
    }

    private function isMailshotCancelled($mailshot_id) {
        $sql = 'SELECT date_sent, cancelled FROM #__ra_mail_shots WHERE id=' . (int) $mailshot_id;
        $item = $this->toolsHelper->getItem($sql);
        return $this->hasMailshotDate($item->date_sent) || (bool) $item->cancelled;
    }

    /**
     * Permanently delete a mailshot draft. Callers must check authorisation before calling.
     */
    public function discardMailshot($mailshot_id) {
        $sql = 'DELETE FROM #__ra_mail_shots WHERE id=' . (int) $mailshot_id;
        return $this->toolsHelper->executeCommand($sql);
    }

    public function sendRenewal($user_id, $list_id = 0) {
        /*
         * Invoked from batch program renewals.php and via dashboard
         * seeks all subscription for the given user, processes renewals
         * If value given for list_id restricts processing to that list
         *
         * first check that user_id is still valid (user may have been deleted)
         */
//        if ($this->validSubscription($subscription_id) == false) {
//            return;
//        }
//        die("id=$id<br>");
        $app = Factory::getApplication();

        $sql = 'SELECT username, block, requireReset ';
        $sql .= 'from `#__users` WHERE id=' . $user_id;
//        echo $sql . '<br>';

        $item = $this->toolsHelper->getItem($sql);
        // This check should not be necessary, but inserted as belt-and-braces
        if ($item->block == 1) {
            echo "User $item->username is blocked<br>";
            $app->enqueueMessage('User ' . $item->username . ' is blocked', 'warning');
            return false;
        }
        // This check should not be necessary, but inserted as belt-and-braces
        if ($item->requireReset == 1) {
            echo "A password reset is required for User $item->username<br>";
            $app->enqueueMessage('A reset is required for User ' . $item->username, 'warning');
            return false;
        }

//      get component parameters
        $setup = $this->getEmailSetup();
        if ($setup === false) {
            $this->message = 'Email setup not found';
            return false;
        }
        $body = '<i>' . $setup->email_header . '</i><br>';
        $website_base = rtrim($setup->website, '/') . '/';
//        echo 'base ' . $website_base . '<br>';

        $sql = 'SELECT s.id, s.user_id, s.list_id, s.expiry_date, datediff(s.expiry_date, CURRENT_DATE) AS days_to_go, ';
        $sql .= 'l.group_code, l.name as "List", ';
        $sql .= 'u.name AS "Recipient", u.email, u.block, p.preferred_name, ';
        $sql .= 'o.name as "Owner", o.email as reply_to ';
        $sql .= 'FROM `#__ra_mail_lists` AS l ';
        $sql .= 'INNER JOIN `#__ra_mail_subscriptions` AS s ON s.list_id = l.id ';
        $sql .= 'LEFT JOIN `#__users` AS u ON u.id = s.user_id ';
        $sql .= 'INNER JOIN `#__ra_profiles` AS p ON p.id = u.id ';
        $sql .= 'LEFT JOIN `#__users` AS o ON o.id = l.owner_id ';
        $sql .= 'WHERE s.user_id=' . $user_id;
        if ($list_id > 0) {
            $sql .= ' AND s.list_id=' . $list_id;
        }
        echo $sql . '<br>';

//        var_dump($owner);
//        die;
//        echo $this->toolsHelper->showQuery($sql);
        $rows = $this->toolsHelper->getRows($sql);

        foreach ($rows as $row) {
//            var_dump($row);
            $owner = $this->lookupOwner($row->list_id);
            $email = $row->email;
            $pretty_date = HTMLHelper::_('date', $row->expiry_date, 'd-M-Y');
            $body .= 'Hi ' . $row->preferred_name . '(' . $row->Recipient . ')<br>';
            $body .= '<b>List: ' . $row->group_code . ' ' . $row->List . '</b><br>';
            $body .= '<b>Owned by: ' . $owner->preferred_name . '</b><br>';
            $body .= 'Your subscription to receive emails from MailMan ';
            if ($row->days_to_go < 0) {
                $body .= 'expired on ' . $pretty_date;
            } else {
                $body .= 'will expire on ' . $pretty_date;
            }
            $body .= ', so we want to make sure you are still happy to continue.<br>';
            $body .= '<br>';

// Show details of Mailshots for this list
            $body .= $this->mailshotDetails($row->list_id, $row->user_id);

            $token = $this->encodeToken($row->id, 3, $row->user_id);   // bump
            $link = $this->toolsHelper->buildLink($website_base . 'index.php?option=com_ra_mailman&task=mail_lst.processEmail&token=' . $token, 'Renew');
            $body .= 'To renew your subscription for another year please click ' . $link . '<br>';

            $token = $this->encodeToken($row->id, 2, $row->user_id);   // cancel
            $link = $this->toolsHelper->buildLink($website_base . 'index.php?option=com_ra_mailman&task=mail_lst.processEmail&token=' . $token, 'Cancel');
            $body .= 'If you want to cancel your subscription please click ' . $link . '<br>';
            $body .= '<br>';
            if ($list_id == 0) {
                $token = $this->encodeToken($row->id, 5, $row->user_id);   // bump all
                $link = $this->toolsHelper->buildLink($website_base . 'index.php?option=com_ra_mailman&task=mail_lst.processEmail&token=' . $token, 'Renew');
                $body .= 'To renew <b>ALL</b> your subscription for another year please click ' . $link . '<br>';

                $token = $this->encodeToken($row->id, 4, $row->user_id);   // cancel all
                $link = $this->toolsHelper->buildLink($website_base . 'index.php?option=com_ra_mailman&task=mail_lst.processEmail&token=' . $token, 'Cancel');
                $body .= 'If you want to cancel <b>ALL</b> your subscription please click ' . $link . '<br>';
            }
            $objSubscription = new SubscriptionHelper;
            $objSubscription->list_id = $row->list_id;
            $objSubscription->user_id = $row->user_id;
            $objSubscription->getData();
            $date = Factory::getDate('now', Factory::getConfig()->get('offset'));
            $objSubscription->reminder_sent = $date->toSql(true);
            $objSubscription->update();
        }

        $body .= $setup->email_footer;
        $body .= '';

        $title = 'MailMan Renewal required - ' . $row->List . ' for group ' . $row->group_code;
        echo $item->email . '<br>';
        echo $title . '<br>';
        echo $body . '<br>';
        echo 'emails ' . $row->email . '&' . $owner->email . '<br>';
//        return $this->sendEmail('webmaster@bigley.me.uk', $item->reply_to, $title, $body, '');
        $this->message = 'An email has been sent to User ' . $row->preferred_name;
        return $this->toolsHelper->sendEmail($row->email, $owner->email, $title, $body, '');
    }

    private function storeMessage($mailshot_id, $mailshot_body) {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true);

        $fields = array(
            $db->quoteName('final_message') . '=' . $db->quote($mailshot_body)
        );

// Conditions for which records should be updated.
        $conditions = array(
            $db->quoteName('id') . ' = ' . $db->quote($mailshot_id)
        );

        $query->update($db->quoteName('#__ra_mail_shots'))->set($fields)->where($conditions);
        $db->setQuery($query);
        if ($db->execute()) {
//            $this->message .= $mailshot_body;                           // Debug
            return 1;
        }
        return 0;
    }

    public function showSubscriptionDetails($id) {
        // Invoked from the backend - SubscriptionController
        // and front end - ProfileController


        $toolsHelper = new ToolsHelper;
//        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
//        $wa->registerAndUseStyle('ramblers', 'com_ra_tools/ramblers.css');

        $sql = 'SELECT u.name, u.email, l.name as `list`, l.group_code, ';
        $sql .= 'a.list_id, a.user_id, a.record_type, a.method_id, a.expiry_date, ';
        $sql .= 'a.reminder_sent, a.ip_address, a.state, ';
        $sql .= 'p.preferred_name, m.name AS `method`, ma.name AS `access` ';
        $sql .= 'FROM #__ra_mail_subscriptions AS a ';
        $sql .= 'LEFT JOIN #__ra_mail_access AS ma ON ma.id = a.record_type ';
        $sql .= 'LEFT JOIN `#__ra_mail_methods` AS `m` ON m.id = a.method_id ';
        $sql .= 'LEFT JOIN `#__ra_mail_lists` AS l ON l.id = a.list_id ';
        $sql .= 'LEFT JOIN `#__users` AS u ON u.id = a.user_id ';
        $sql .= 'LEFT JOIN `#__ra_profiles` AS p ON p.id = a.user_id ';
        $sql .= "WHERE a.id=$id";

        $item = $toolsHelper->getItem($sql);
        if ($toolsHelper->isSuperuser()) {
            echo 'User_id <b>' . $item->user_id . '</b><br>';
        }
        echo 'Real Name: <b>' . $item->name . '</b><br>';
        echo 'Preferred Name: <b>' . $item->preferred_name . '</b><br>';
        echo 'Email: <b>' . $item->email . '</b><br>';
        echo 'List: ' . $item->list_id . ' <b>' . $item->group_code . ' <b>' . $item->list . '</b></b><br>';
        echo 'Access ' . $item->record_type . ' <b>' . $item->access . '</b><br>';
        echo 'Method of subscribing ' . $item->method_id . ' <b>' . $item->method . '</b><br>';
        //
        echo 'Expires <b>' . HTMLHelper::_('date', $item->expiry_date, 'd-M-Y') . '</b><br>';
        if (!is_null($item->reminder_sent)) {
            echo 'Reminder <b>' . HTMLHelper::_('date', $item->reminder_sent, 'd-M-Y') . '</b><br>';
        }
        echo 'Last IP address <b>' . $item->ip_address . '</b><br>';
        echo 'Status ' . $item->state . '<b>';
        if ($item->state == 1) {
            echo ' Active';
        } else {
            echo ' Inactive';
        }
        echo '</b><br>';
        echo '<h2>Audit details</h2>';

        $sql = "SELECT date_format(a.created,'%d/%m/%y') as 'Date', ";
        $sql .= "time_format(a.created,'%H:%i') as 'Time', ";
        $sql .= "a.field_name, a.old_value, ";
        $sql .= "a.new_value, a.ip_address, ";
        $sql .= "u.name ";
        $sql .= "FROM #__ra_mail_subscriptions_audit AS a ";
        $sql .= "LEFT JOIN `#__users` AS u ON u.id = a.created_by ";
        $sql .= "WHERE object_id=$id ORDER BY created DESC";

        $rows = $toolsHelper->getRows($sql);
        echo "<br>ShowAudit<br>";
        $objTable = new ToolsTable;
        $objTable->add_header("Update user,Date,Time,Field,Old,New,IP Address");
        foreach ($rows as $row) {
            $objTable->add_item($row->name);
            $objTable->add_item($row->Date);
            $objTable->add_item($row->Time);
            $objTable->add_item($row->field_name);
            $objTable->add_item($row->old_value);
            $objTable->add_item($row->new_value);
            $objTable->add_item($row->ip_address);
            $objTable->generate_line();
        }
        $objTable->generate_table();
    }

    public function subscribe($list_id, $user_id, $record_type, $method_id, $force = false) {
// Subscribes the given user to the given list
// if invoked from the front-end, $user_id will usually be the current user,
// but from the back-end, or if invoked from view list_select, it could be any user
//
// $record_type (from back end) could be 1=Subscription or 2=author
//
// $force controls whether a previously cancelled (state=0) or purged (state=-2)
// subscription can be silently reactivated. Passive imports and ordinary
// subscribe requests do not reinstate an opted-out subscription. The explicit
// administrator resubscribe action passes true.
        if (JDEBUG) {
            $message = "Creating subscription for list=" . $list_id . ', user=' . $user_id;
            $message .= ", record_type=" . $record_type . ', method_id=' . $method_id;
            Factory::getApplication()->enqueueMessage($message, 'info');
        }
        // in mail_lists, record_type signifies open/closed
        $sql = 'SELECT group_code, name, record_type, home_group_only ';
        $sql .= 'FROM `#__ra_mail_lists` ';
//        $sql .= 'LEFT JOIN #__ra_mail_access AS ma ON ma.id = s.record_type ';
        $sql .= 'WHERE id=' . $list_id;
        $list = $this->toolsHelper->getItem($sql);

        // in subscriptions, record_type signifies type of access
        $sql = 'SELECT s.id, s.record_type, s.state, ma.name ';
        $sql .= 'FROM #__ra_mail_subscriptions as s ';
        $sql .= 'INNER JOIN `#__ra_mail_lists` AS l ON l.id = s.list_id ';
        $sql .= 'LEFT JOIN #__ra_mail_access AS ma ON ma.id = s.record_type ';
        $sql .= 'WHERE s.user_id=' . $user_id;
        $sql .= ' AND s.list_id=' . $list_id;
        $item = $this->toolsHelper->getItem($sql);
        if ($item) {
            if (($item->state == 1) AND ($item->record_type == $record_type)) {
                $this->message = 'User is already subscribed to ' . $list->name . ' as ' . $item->name;
                return false;
            }
            if (!$force AND (($item->state == 0) OR ($item->state == -2))) {
                $this->message = 'User previously unsubscribed from ' . $list->name . ' - not re-subscribing automatically';
                return false;
            }
        }

//  Check that user is in the correct group
        if ($list->home_group_only == '1') {
            $sql = 'SELECT home_group FROM #__ra_profiles ';
            $sql .= 'WHERE id=' . $user_id;
            $home_group = $this->toolsHelper->getValue($sql);
            if ($list->group_code != $home_group) {
                $this->message = 'You cannot subscribe to ' . $list->name . ' because it is only open to ' . $list->group_code;
                return false;
            }
        }

        $state = 1;       // Active
        if ($this->updateSubscription($list_id, $user_id, $record_type, $method_id, $state)) {
            if ($this->user_id == $user_id) {
                $message = 'You have ';
            } else {
                $message = 'User has been ';
            }
            $message .= $this->message;
            $message .= ' ' . $list->group_code . ' ' . $list->name;
            $this->message = $message;
            return true;
        } else {
// error will already have been displayed
            return false;
        }
    }

    public function unsubscribe($list_id, $user_id, $method_id) {
        $sql = 'SELECT id, record_type FROM #__ra_mail_subscriptions WHERE user_id=' . $user_id;
        $sql .= ' AND list_id=' . $list_id;
        $item = $this->toolsHelper->getItem($sql);
        if (is_null($item)) {
            $this->message = 'You are not already subscribed to this list';
            $this->message .= $sql;
            return false;
        }
        $record_type_original = $item->record_type;
// Check that this is not a closed list
        $sql = 'SELECT * FROM `#__ra_mail_lists` WHERE id=' . $list_id;
//        Factory::getApplication()->enqueueMessage($sql, 'notice');
        $item = $this->toolsHelper->getItem($sql);
// Extra check if we are in the front end
        if (JPATH_BASE == JPATH_SITE) {
//            $this->message = 'You are in the front end';
            if (!$item->record_type == 'O') {
                $this->message = 'You cannot unsubscribe from ' . $item->name . ' because it is a Closed list';
                return false;
            }
        }
        $state = 0;       // Cancelled
        if ($this->updateSubscription($list_id, $user_id, $record_type_original, $method_id, $state)) {
            $message = (JPATH_BASE == JPATH_SITE) ? 'User has been ' : $message = 'User has been Unsubscribed from ';
        }
        $message .= ' ' . $item->group_code . ' ' . $item->name;
        $this->message = $message;
    }

    public function updateDate($mailshot_id, $date_field) {
        $dateTimeNow = Factory::getDate()->toSql();
        $sql = 'UPDATE #__ra_mail_shots SET ';
        $sql .= $this->db->quoteName($date_field) . '=' . $this->db->quote($dateTimeNow);
        $sql .= ' WHERE ' . $this->db->quoteName('id') . ' = ' . $this->db->quote($mailshot_id);
        if ($this->toolsHelper->executeCommand($sql)) {
            return true;
        } else {
            return false;
        }
    }

    public function updateOutstanding($maillist_id, $value) {
        $sql = 'UPDATE #__ra_mail_lists ';
        $sql .= 'SET emails_outstanding=' . (INT) $value;
        $sql .= ' WHERE id=' . (INT) $maillist_id;
        if ($this->toolsHelper->executeCommand($sql)) {
            return true;
        } else {
            return false;
        }
    }

    public function updateSubscription($list_id, $user_id, $record_type, $method_id, $state) {
        /*
         * Can cancel a subscription or set one up
         * If no record exists in #__ra_mail_subscriptions, one will be created
         * list_id - id of the particular mailing list
         * record_type - 1 = user, 2 = Author, 3 = Owner
         * method_id - 1 = User self registered, 2 = Administrator, 3 = corporate feed,
         *             4 = MailChimp, 5 = CSV file, 6 = Unscribed via link, 7 = Administrator from front end
         *             8 = User self registration, 9 = Batch housekeeping
         * user_id -  User that subscribed/Unsubscribed
         * state - 1 = current, 0 = Cancelled

         */
        //       $message = 'Helper: subscribing user ' . $user_id . ' to ' . $list_id;
        //       $message .= ', method=' . $method_id . ', state=' . $state;
        //       Factory::getApplication()->enqueueMessage($message, 'info');
        $objSubscription = new SubscriptionHelper;
        $objSubscription->list_id = $list_id;
        $objSubscription->user_id = $user_id;

        if ($objSubscription->getData()) {
//            Factory::getApplication()->enqueueMessage('UpdateSubscription1: type=' . $objSubscription->record_type . ',method=' . $objSubscription->record_type . ', state=' . $objSubscription->state . ',modified_by=' . $objSubscription->modified_by . ', id=' . $objSubscription->id, 'notice');
            $objSubscription->record_type = $record_type;
            // don't allow MaillChimp or self registration to be overwritten by Corporate feed
            $valid = array(2, 5, 7, 9);
            if (in_array($objSubscription->method_id, $valid)) {
                $objSubscription->method_id = $method_id;
            }
            $objSubscription->state = $state;
            if ($state < 1) {  // 0 or -2
                $objSubscription->resetExpiry();
            } else {
                // advance expiry_date by 12 months
                $objSubscription->bumpExpiry();
            }
//            Factory::getApplication()->enqueueMessage("UpdateSubscription2: type=$record_type,method=$record_type, state=$state", 'notice');
            $return = $objSubscription->update();
        } else {
            /*
              Subscribe
              $objSubscription->bumpExpiry();

              Unsubscribe
              $objSubscription->resetExpiry();

             */
// If state is zero, we are unsubscribing the old user - so we
// don't care if record is present or not
            if ($state == 0) {
                $return = 0;
            } else {
                // Subscription record not yet present
                $objSubscription->message = '';
//                Factory::getApplication()->enqueueMessage("UpdateSubscription: record NOT found", 'notice');
                $objSubscription->record_type = $record_type;
                $objSubscription->method_id = $method_id;
                $objSubscription->state = $state;
                // Set expiry date to 12 months time
                $objSubscription->bumpExpiry();
// If enrolment is via MailChimp or Corporate feed, expiry date will be set in the class
                $return = $objSubscription->add();
            }
        }
        if ($return) {

        } else {
            Factory::getApplication()->enqueueMessage('UpdateSubscription: action=' . $objSubscription->message, 'error');
        }
        $this->message = $objSubscription->action;
        return $return;
    }

    private function validSubscription($id) {
        $sql = 'SELECT s.user_id, l.name, u.username, u.block ';
        $sql .= 'FROM `#__ra_mail_subscriptions` AS s  ';
        $sql .= 'LEFT JOIN `#__ra_mail_lists` AS l ON l.id  = s.list_id ';
        $sql .= 'LEFT JOIN `#__users` AS u ON u.id = s.user_id ';
        $sql .= 'WHERE s.id=' . $id;
        $item = $this->toolsHelper->getItem($sql);
        if ($item->block == 1) {
            echo "User $item->username is blocked<br>";
            // Cancel this subscription

            return false;
        }
        if ((is_null($item->name) OR (is_null($item->username)))) {
            echo "Duff  $id, user=$item->user_id<br>";
//            return false;



            Factory::getApplication()->enqueueMessage('Invalid subscription deleted ' . $id, 'info');
            $sql = 'DELETE FROM `#__ra_mail_subscriptions_audit` WHERE object_id=' . $id;
            $this->toolsHelper->executeCommand($sql);
            $sql = 'DELETE FROM `#__ra_mail_subscriptions` WHERE id=' . $id;
            $this->toolsHelper->executeCommand($sql);
            return false;
        }
        return true;
    }

}
