<?php

namespace NewSolari\Core\Tests\Unit\Support;

use Illuminate\Support\Facades\Route;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\Json;
use NewSolari\Core\Support\MalformedDataException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A narrowing failure answers with the status of the data's origin, through the app's own
 * exception handler: 422 naming the path for client input (not logged), 502 without the
 * upstream's details, 500 for our own data. The same read without the helpers is a TypeError
 * (shown last), which the handler turns into a 500 whoever is at fault.
 */
class MalformedDataExceptionTest extends TestCase
{
    /** An id that should be a string but is a list (a string parameter refuses it even without strict_types). */
    private const BODY = '{"items":[{"id":[7]}]}';

    protected function setUp(): void
    {
        parent::setUp();
        Route::get('/__g10/malformed/{origin}', static function (string $origin) {
            $body = Json::decodeObject(self::BODY, DataOrigin::from($origin));

            return ['id' => ArrayShape::string($body, 'items.0.id', DataOrigin::from($origin))];
        });
        Route::get('/__g10/unchecked', static function () {
            $body = json_decode(self::BODY, true);

            return ['id' => self::needsString($body['items'][0]['id'])];
        });
        // a controller action with the standard rethrow clause before its broad catch (BaseController)
        Route::get('/__g10/rethrown/{origin}', static function (string $origin) {
            try {
                return ['id' => ArrayShape::string(Json::decodeObject(self::BODY), 'items.0.id', DataOrigin::from($origin))];
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface|\Illuminate\Http\Exceptions\HttpResponseException|\Illuminate\Validation\ValidationException $e) {
                throw $e;
            } catch (\Exception) {
                return response()->json(['value' => false, 'result' => 'Failed to read', 'code' => 500], 500);
            }
        });
    }

    #[Test]
    public function the_standard_rethrow_clause_passes_it_to_the_handler(): void
    {
        // it was a plain exception: the broad catch made every origin its own 500
        $response = $this->getJson('/__g10/rethrown/input');

        $response->assertStatus(422);
        $this->assertSame(['items.0.id' => ['items.0.id must be a string, array given.']], $response->json('errors'));
        $this->getJson('/__g10/rethrown/upstream')->assertStatus(502);
    }

    #[Test]
    public function its_status_is_the_origins(): void
    {
        foreach ([[DataOrigin::Input, 422], [DataOrigin::Upstream, 502], [DataOrigin::Internal, 500]] as [$origin, $status]) {
            $e = new MalformedDataException($origin, 'a', 'a string', 'int');
            $this->assertInstanceOf(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface::class, $e);
            $this->assertSame($status, $e->getStatusCode());
            $this->assertSame([], $e->getHeaders());
        }
    }

    #[Test]
    public function our_own_data_is_a_500_that_does_not_name_the_path_outside_debug(): void
    {
        config(['app.debug' => false]);

        $response = $this->getJson('/__g10/malformed/internal');

        $response->assertStatus(500);
        $this->assertSame(500, $response->json('code'));
        $this->assertStringNotContainsString('items.0.id', (string) $response->getContent());
    }

    private static function needsString(string $id): string
    {
        return $id;
    }

    #[Test]
    public function client_input_is_a_422_that_names_the_path(): void
    {
        $response = $this->getJson('/__g10/malformed/input');

        $response->assertStatus(422);
        $this->assertSame(false, $response->json('value'));
        $this->assertSame(422, $response->json('code'));
        $this->assertSame(['items.0.id' => ['items.0.id must be a string, array given.']], $response->json('errors'));
    }

    #[Test]
    public function an_upstream_response_is_a_502_without_its_details(): void
    {
        $response = $this->getJson('/__g10/malformed/upstream');

        $response->assertStatus(502);
        $this->assertSame(502, $response->json('code'));
        $this->assertStringNotContainsString('items.0.id', (string) $response->getContent());
    }

    #[Test]
    public function our_own_data_is_a_500(): void
    {
        $this->getJson('/__g10/malformed/internal')->assertStatus(500);
    }

    #[Test]
    public function only_client_input_is_kept_out_of_the_log(): void
    {
        $this->assertTrue((new MalformedDataException(DataOrigin::Input, 'a', 'a string', 'int'))->report(), 'input: handled, not logged');
        $this->assertFalse((new MalformedDataException(DataOrigin::Upstream, 'a', 'a string', 'int'))->report(), 'upstream: logged');
        $this->assertFalse((new MalformedDataException(DataOrigin::Internal, 'a', 'a string', 'int'))->report(), 'internal: logged');
    }

    #[Test]
    public function the_unchecked_read_is_a_type_error_500_whatever_the_origin(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(\TypeError::class);
        $this->getJson('/__g10/unchecked');
    }
}
