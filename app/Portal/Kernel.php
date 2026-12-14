<?php
declare(strict_types=1);

namespace Portal;

/** Sends a request to the home page or to one of the modules. */
final class Kernel
{
    /** Address prefix => class with a static handle(string $path): Response. */
    private const MODULES = ['/medcare' => \MedCare\App::class, '/attendance' => \Attendance\App::class];

    /**
     * Attendance is closed until its staff list and rules are checked. Its data stays as it is.
     * To open it for everybody, return true here. start-local.bat opens it on your own computer.
     */
    public static function isAttendanceOpen(): bool
    {
        return getenv('PORTAL_ATTENDANCE_OPEN') === '1';
    }

    public static function run(): void
    {
        header_remove('X-Powered-By');
        try {
            $response = self::handle(Request::path());
        } catch (SetupProblem $problem) {
            Log::error($problem);
            $response = self::message('The portal is not ready yet', $problem->getMessage(), 503);
        } catch (\Throwable $error) {
            Log::error($error);
            $response = self::message('Something went wrong',
                'The action could not be completed. Details were written to the log file.', 500);
        }
        $response->send();
    }

    private static function handle(string $path): Response
    {
        foreach (self::MODULES as $prefix => $module) {
            if ($path === $prefix || str_starts_with($path, "$prefix/")) {
                if ($prefix === '/attendance' && !self::isAttendanceOpen()) {
                    return self::message('Coming soon', 'Attendance is not open yet.', 200);
                }
                return $module::handle(substr($path, strlen($prefix)) ?: '/');
            }
        }
        if ($path === '/' || $path === '/index.php') {
            return new Response(view('home'));
        }
        return self::message('Not found', 'This page does not exist.', 404);
    }

    private static function message(string $title, string $message, int $status): Response
    {
        if (Request::wantsJson()) {
            return Response::json(['errors' => [$message]], $status);
        }
        return new Response(view('message', ['title' => $title, 'message' => $message]), $status);
    }
}
