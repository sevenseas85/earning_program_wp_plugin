<?php
namespace Vorwerk\Portal\Api;

final class Router
{
    public const NS = 'vorwerk/v1';

    public static function hooks(): void
    {
        add_action('rest_api_init', static function (): void {
            (new AuthController())->register();
            (new EnrollmentController())->register();
            (new SalesController())->register();
            (new DashboardController())->register();
            (new AdminController())->register();
            (new NotificationController())->register();
        });
    }
}
