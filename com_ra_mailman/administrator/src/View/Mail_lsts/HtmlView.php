<?php

/**
 * @version    4.5.3
 * @package    com_ra_mailman
 * @author     Charlie Bigley <webmaster@bigley.me.uk>
 * @copyright  2023 Charlie Bigley
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * 01/01/23 CB set up canDo for
 * 01/01/24 CB use ContentHelper->getActions
 * 29/01/24 CB delete button
 * 04/10/24 CB use getIdentity instead of getUser
 * 13/02/25 CB replace getIdentity with $this->getCurrentUser
 * 18/02/25 CB always show Cancel button
 * 20/03/25 CB Return to Dashboard
 * 06/-8/25 CB warning if email logging is active
 * 11/08/25 CB new mechanism for send
 * 25/08/25 CB Help
 * 04/11/26 CB delete references to legacy Sidebar for J6 compatibility
 * 09/12/26 CB delete unused defineActions, sendButton, scheduleButton, discardButton, cancelButton
 */

namespace Ramblers\Component\Ra_mailman\Administrator\View\Mail_lsts;

// No direct access
defined('_JEXEC') or die;

use \Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use \Joomla\CMS\Component\ComponentHelper;
use \Joomla\CMS\Factory;
use Joomla\CMS\Helper\ContentHelper;
use \Joomla\CMS\Toolbar\Toolbar;
use \Joomla\CMS\Toolbar\ToolbarHelper;
use \Joomla\CMS\Language\Text;
use \Joomla\CMS\Form\Form;
use \Joomla\CMS\Uri\Uri;
use \Joomla\CMS\User\CurrentUserInterface;
use \Joomla\Component\Content\Administrator\Extension\ContentComponent;
use Ramblers\Component\Ra_mailman\Site\Helpers\Mailhelper;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsHelper;

/**
 * View class for a list of Mail_lists.
 *
 * @since  1.0.6
 */
class HtmlView extends BaseHtmlView implements CurrentUserInterface {

    protected $canDo;
    protected $items;
    protected $mailshot_send_message;
    protected $max_online_send;
    public $mailHelper;
    public $toosHelper;
    protected $pagination;
    protected $state;
    protected $user;
    protected $user_id;

    /**
     * Display the view
     *
     * @param   string  $tpl  Template name
     *
     * @return void
     *
     * @throws Exception
     */
    public function display($tpl = null) {
        $layout = Factory::getApplication()->input->getWord('layout', '');
        $this->user = $this->getCurrentUser();
        $this->state = $this->get('State');
        $this->items = $this->get('Items');
        $this->pagination = $this->get('Pagination');
        $this->filterForm = $this->get('FilterForm');
        $this->activeFilters = $this->get('ActiveFilters');

// Check for errors.
        if (count($errors = $this->get('Errors'))) {
            throw new \Exception(implode("\n", $errors));
        }

        $params = ComponentHelper::getParams('com_ra_tools');
        $email_log_level = $params->get('email_log_level', '0');
        // Log level -2 is solely to benchmark the overhead of sending via SMTP
        if ($email_log_level < 0) {
            Factory::getApplication()->enqueueMessage('Email logging is in Benchmark mode: ' . $email_log_level, 'warning');
        }
        $params = ComponentHelper::getParams('com_ra_mailman');
        $this->max_online_send = $params->get('max_online_send', 100);
        $this->mailshot_send_message = $params->get('mailshot_send_message', 'Waiting for batch job');
        $this->mailHelper = new MailHelper;
        $this->toolsHelper = new ToolsHelper;
        $this->addToolbar();
        parent::display($tpl);
    }

    /**
     * Add the page title and toolbar.
     *
     * @return  void
     *
     * @since   1.0.6
     */
    protected function addToolbar() {
        $app = Factory::getApplication();
// Suppress menu side panel
        $app->input->set('hidemainmenu', true);
        $state = $this->get('State');
        $this->canDo = ContentHelper::getActions('com_ra_mailman');
        // find which layout is in use

        $layout = $app->input->getCmd('layout', 'new');
        if ($layout == 'statistics') {
            if (!$this->canDo->get('core.delete')) {
                throw new \Exception('Access denied', 404);
            }
            ToolbarHelper::title(Text::_('Delete Mailing list'), "generic");
        } else {
            ToolbarHelper::title(Text::_('Mailing lists'), "generic");

            $toolbar = Toolbar::getInstance('toolbar');

// Check if the form exists before showing the add/edit buttons
            $formPath = JPATH_COMPONENT_ADMINISTRATOR . '/src/View/Mail_lsts';

            if (file_exists($formPath)) {
                if ($this->canDo->get('core.create')) {
                    $toolbar->addNew('mail_lst.add');
                }
            } else {
                if (JDEBUG) {
                    echo 'Unable to find ' . $formpath . '<br>';
                }
            }

            if ($this->canDo->get('core.edit.state')) {
                $dropdown = $toolbar->dropdownButton('status-group')
                        ->text('JTOOLBAR_CHANGE_STATUS')
                        ->toggleSplit(false)
                        ->icon('fas fa-ellipsis-h')
                        ->buttonClass('btn btn-action')
                        ->listCheck(true);

                $childBar = $dropdown->getChildToolbar();

                //          if (isset($this->items[0]->state)) {
                //              $childBar->publish('mail_lst.publish')->listCheck(true);
                //              $childBar->unpublish('mail_lst.unpublish')->listCheck(true);
//                $childBar->edit('mail_lst.edit')->listCheck(true);
//            } elseif (isset($this->items[0])) {
// If this component does not use state then show a direct delete button as we can not trash}
            }
            $toolbar->delete('mail_lst.delete')
                    ->text('JTOOLBAR_DELETE')
                    ->message('JGLOBAL_CONFIRM_DELETE')
                    ->listCheck(true);
//        }
            $toolbar->standardButton('nrecords')
                    ->icon('fa fa-info-circle')
                    ->text(number_format($this->pagination->total) . ' Records')
                    ->task('')
                    ->onclick('return false')
                    ->listCheck(false);
        }
        ToolbarHelper::cancel('mail_lsts.cancel', 'Return to Dashboard');
        $help_url = 'https://docs.stokeandnewcastleramblers.org.uk/mail-manager.html?view=article&id=420:mm-02-2-mailing-lists&catid=34';
        ToolbarHelper::help('', false, $help_url);
    }

    /**
     * Method to order fields
     *
     * @return void
     */
    protected function getSortFields() {
        return array(
            'a.`description`' => Text::_('COM_RA_MAILMAN_MAIL_LSTS_DESCRIPTION'),
            'a.`group_code`' => Text::_('COM_RA_MAILMAN_MAIL_LSTS_GROUP_CODE'),
            'a.`name`' => Text::_('COM_RA_MAILMAN_MAIL_LSTS_NAME'),
            'a.`home_group_only`' => Text::_('COM_RA_MAILMAN_MAIL_LSTS_HOME_GROUP_ONLY'),
            'a.`chat_list`' => Text::_('COM_RA_MAILMAN_MAIL_LSTS_CHAT_LIST'),
        );
    }

    /**
     * Check if state is set
     *
     * @param   mixed  $state  State
     *
     * @return bool
     */
    public function getState($state) {
        return isset($this->state->{$state}) ? $this->state->{$state} : false;
    }

}
