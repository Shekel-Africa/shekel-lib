<?php

namespace Shekel\ShekelLib\Tests\ErrorAlerts;

use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;
use Shekel\ShekelLib\ErrorAlerts\ErrorTextMask;

/** All values here are made up. */
class ErrorTextMaskTest extends TestCase
{
    /**
     * @dataProvider messages
     */
    public function test_it_masks(string $raw, string $masked): void
    {
        $this->assertSame($masked, ErrorTextMask::mask($raw));
    }

    public static function messages(): array
    {
        return [
            'email' => ['Mail to jane.o\'doe+x@mail.example.com failed', 'Mail to [email] failed'],
            'encoded email' => ['No user jane%40example.com', 'No user [email]'],
            'international phone' => ['SMS to +234 801 234 5678 failed', 'SMS to [number] failed'],
            'local phone' => ['SMS to 0801-234-5678 failed', 'SMS to [number] failed'],
            'long digit run' => ['Account 0123456789012 NUBAN12345 rejected', 'Account [number] NUBAN[number] rejected'],
            'short numbers stay' => ['cURL error 28 after 5001 ms', 'cURL error 28 after 5001 ms'],
            'uuid' => ['Client 4f1c2a9e-1111-4222-8333-444455556666 missing', 'Client [uuid] missing'],
            'opaque id' => ['VIN 1HGCM82633A004352 not found', 'VIN [token] not found'],
            'bearer token' => ['Got 401 for Bearer abc.def-ghi', 'Got 401 for Bearer [redacted]'],
            'jwt' => ['bad eyJhbGciOi.eyJzdWIiOi.sig', 'bad [redacted]'],
            'provider key' => ['Key sk_test_abcdefgh12 refused', 'Key [token] refused'],
            'named secrets' => ['api_key=abc123 otp: 4821 bvn=22123456789', 'api_key=[redacted] otp: [redacted] bvn=[redacted]'],
            'named person' => ['first_name=Jane, last_name: "Doe"', 'first_name=[redacted]'],
            'camel case secrets' => ['clientSecret=abc userPassword: hunter2 authToken=>xyz', 'clientSecret=[redacted] userPassword: [redacted] authToken=>[redacted]'],
            'password with delimiters' => ['password=ab,c;d&e}f rejected', 'password=[redacted] rejected'],
            'camel case codes' => ['userPin=4821 otpCode: 99 shipping: late', 'userPin=[redacted] otpCode: [redacted] shipping: late'],
            'unquoted full name' => ['full_name=Jane Mary Doe, status=failed', 'full_name=[redacted], status=failed'],
            'unquoted account name' => ['accountName: Jane Doe Ventures', 'accountName: [redacted]'],
            'unquoted address' => ['address=12 Example Close, Ikeja, Lagos loan_id=7', 'address=[redacted] loan_id=7'],
            'class names stay' => ['TokenMismatchException: CSRF token mismatch in App\TokenService::issue', 'TokenMismatchException: CSRF token mismatch in App\TokenService::issue'],
            'phone against punctuation' => ['tel.0801 234 5678 [0801 234 5678]', 'tel.[number] [[number]]'],
            'laravel http error' => ["HTTP request returned status code 422:\nJane Doe is blocked", 'HTTP request returned status code 422: [data removed]'],
            'colon after a name' => ['full_name=First: reason', 'full_name=[redacted]'],
            'colon after a full name' => ['customer_name: Jane Doe: blocked', 'customer_name: [redacted]'],
            'name beside a secret' => ['password=abc,full_name=Jane Doe', 'password=[redacted]'],
            'quoted name beside a secret' => ['token=abc,full_name="Jane Doe" failed', 'token=[redacted]'],
            'quoted secret beside a code' => ['pin=1,clientSecret="a b" refused', 'pin=[redacted] refused'],
            'several cookies' => ["Cookie: session=abc; remember=Jane; x=1\nnext line", 'Cookie: [redacted] next line'],
            'url' => ['GET https://u:pw@api.example.com/v3/users?email=jane@example.com failed', 'GET https://[redacted]@api.example.com/v3/users?[query] failed'],
            'quoted name' => ["No user named 'Jane Doe' found", "No user named '?' found"],
            'quoted identifier stays' => ['Undefined array key "email"', 'Undefined array key "email"'],
            'json body' => ["Client error: `POST https://api.example.com/x` resulted in a `400 Bad Request` response:\n{\"name\":\"Jane\"}", 'Client error: `POST https://api.example.com/x` resulted in a `400 Bad Request` response: [data removed]'],
            'plain body' => ["`400` response:\nJane Doe is not allowed", '`400` response: [data removed]'],
            'array dump' => ["Payload array ( 'name' => 'Jane', )", 'Payload [data removed]'],
            'stack trace' => ["Boom\nStack trace:\n#0 /app/x.php(1): f('Jane')", 'Boom'],
            'trace only' => ["#0 /app/x.php(1): f('Jane')", ''],
            'mysql duplicate' => [
                "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'O'Brien-Jane' for key 'users.name' (Connection: mysql, SQL: insert into users (name) values (O'Brien Jane))",
                "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '?'",
            ],
            'postgres detail' => [
                "SQLSTATE[23505]: Unique violation: duplicate key value violates unique constraint \"users_name_unique\"\nDETAIL:  Key (name)=(Jane Doe) already exists. (SQL: insert into users)",
                "SQLSTATE[23505]: Unique violation: duplicate key value violates unique constraint '?'",
            ],
            'unterminated sql quote' => ["SQLSTATE[42000]: error near 'Jane Doe", "SQLSTATE[42000]: error near '?'"],
        ];
    }

    public function test_a_query_exception_loses_its_bindings(): void
    {
        $arguments = [
            'select * from users where name = ? and email = ?',
            ['Jane Doe', 'jane@example.com'],
            new \PDOException('SQLSTATE[HY000]: General error: 1364 Field has no default value'),
        ];
        // Later Laravel versions take the connection name first.
        if ((new \ReflectionClass(QueryException::class))->getConstructor()->getParameters()[0]->getName() === 'connectionName') {
            array_unshift($arguments, 'mysql');
        }
        $message = (new QueryException(...$arguments))->getMessage();
        $this->assertStringContainsString('Jane Doe', $message);

        $this->assertSame('SQLSTATE[HY000]: General error: 1364 Field has no default value', ErrorTextMask::mask($message));
    }

    public function test_invalid_utf8_and_huge_text_are_handled(): void
    {
        $this->assertStringContainsString('[email]', ErrorTextMask::mask("\xB1\x31 jane@example.com"));
        $started = microtime(true);
        foreach (['a', '1 ', "'", '{', 'a.', '+(', 'Ab1', ' ', 'address= ', 'token-'] as $unit) {
            ErrorTextMask::mask(str_repeat($unit, 200000));
            ErrorTextMask::mask('address='.str_repeat($unit, 200000));
        }
        $this->assertLessThan(2.0, microtime(true) - $started);
    }

    public function test_normalise_ignores_ids_numbers_and_dates(): void
    {
        $this->assertSame(
            ErrorTextMask::normalise('Loan 17 (ref ab12cd) due 2027-01-01 failed'),
            ErrorTextMask::normalise('Loan 9 (ref zz9) due 2027-02-11 failed')
        );
        $this->assertNotSame(ErrorTextMask::normalise('Loan failed'), ErrorTextMask::normalise('Car failed'));
    }
}
