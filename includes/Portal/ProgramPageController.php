<?php
namespace Vorwerk\Portal\Portal;

/** Editor API of the program pages. WordPress lets anyone read published posts over REST; these are for Admin only. */
final class ProgramPageController extends \WP_REST_Posts_Controller
{
    public function get_items_permissions_check($request)
    {
        return current_user_can('vw_manage') ? parent::get_items_permissions_check($request) : $this->denied();
    }

    public function get_item_permissions_check($request)
    {
        return current_user_can('vw_manage') ? parent::get_item_permissions_check($request) : $this->denied();
    }

    public function check_read_permission($post)
    {
        return current_user_can('vw_manage') && parent::check_read_permission($post);
    }

    private function denied(): \WP_Error
    {
        return new \WP_Error('rest_forbidden', __('You do not have access to this resource.', 'vorwerk-earning-portal'), ['status' => rest_authorization_required_code()]);
    }
}
