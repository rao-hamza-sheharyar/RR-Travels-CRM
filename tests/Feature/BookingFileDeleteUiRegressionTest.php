<?php

namespace Tests\Feature;

use App\Http\Controllers\BookingFileController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use Tests\TestCase;

class BookingFileDeleteUiRegressionTest extends TestCase
{
    public function test_delete_api_route_exists(): void
    {
        $route =
            collect(
                Route::getRoutes()
            )->first(
                fn ($route) =>
                    $route->uri()
                        === 'api/booking-files/{fileId}'
                    && in_array(
                        'DELETE',
                        $route->methods(),
                        true
                    )
            );

        $this->assertNotNull(
            $route
        );

        $this->assertStringContainsString(
            BookingFileController::class,
            $route->getActionName()
        );
    }

    public function test_finance_roles_can_delete_booking_files(): void
    {
        $this->assertTrue(
            $this->canDeleteAs(
                'Finance',
                100,
                999
            )
        );

        $this->assertTrue(
            $this->canDeleteAs(
                'Finance Team',
                101,
                999
            )
        );

        $this->assertTrue(
            $this->canDeleteAs(
                'Admin',
                102,
                999
            )
        );

        $this->assertTrue(
            $this->canDeleteAs(
                'Super Admin',
                103,
                999
            )
        );
    }

    public function test_agent_delete_ownership_rule_is_preserved(): void
    {
        $this->assertTrue(
            $this->canDeleteAs(
                'Agent',
                50,
                50
            )
        );

        $this->assertFalse(
            $this->canDeleteAs(
                'Agent',
                50,
                51
            )
        );
    }

    public function test_manager_cannot_delete_another_users_file(): void
    {
        $this->assertFalse(
            $this->canDeleteAs(
                'Manager',
                70,
                71
            )
        );
    }

    public function test_booking_files_panel_renders_server_authorised_delete_button(): void
    {
        $source =
            file_get_contents(
                resource_path(
                    'js/app.jsx'
                )
            );

        $this->assertStringContainsString(
            'BOOKING_FILES_DELETE_UI_V1_20261007',
            $source
        );

        $this->assertStringContainsString(
            'file.can_delete',
            $source
        );

        $this->assertStringContainsString(
            '/api/booking-files/${id}',
            $source
        );

        $this->assertStringContainsString(
            "method: 'DELETE'",
            $source
        );

        $this->assertStringContainsString(
            "'Delete'",
            $source
        );
    }

    private function canDeleteAs(
        string $role,
        int $userId,
        int $uploadedBy
    ): bool {
        $controller =
            app(
                BookingFileController::class
            );

        $request =
            Request::create(
                '/api/booking-files/1',
                'DELETE'
            );

        $user = new User();

        $user->forceFill([
            'id' => $userId,
            'role' => $role,
        ]);

        $request->setUserResolver(
            fn () => $user
        );

        $method =
            new ReflectionMethod(
                BookingFileController::class,
                'canDeleteFile'
            );

        return (bool)
            $method->invoke(
                $controller,
                $request,
                (object) [
                    'uploaded_by' =>
                        $uploadedBy,
                ]
            );
    }
}
