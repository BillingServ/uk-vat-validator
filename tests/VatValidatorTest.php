<?php

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VatValidator\VatValidatorService;

class VatValidatorTest extends TestCase
{
    private VatValidatorService $service;
    private MockHandler $mock;
    private array $requests = [];

    protected function setUp(): void
    {
        $this->mock = new MockHandler();
        $handler = HandlerStack::create($this->mock);
        $handler->push(Middleware::history($this->requests));
        $client = new Client([
            'base_uri' => 'https://api.service.hmrc.gov.uk',
            'headers' => ['Accept' => 'application/vnd.hmrc.2.0+json'],
            'handler' => $handler,
        ]);

        $this->service = new class($client) extends VatValidatorService {
            public function __construct(Client $client)
            {
                $this->client = $client;
                $this->accessToken = 'test-token';
            }
        };
    }

    #[DataProvider('validVatNumbers')]
    public function testVerifyVatNumber(string $vatNumber): void
    {
        $expected = ['target' => ['vatNumber' => $vatNumber]];
        $this->mock->append(new Response(200, [], json_encode($expected)));

        $this->assertSame($expected, $this->service->verifyVatNumber($vatNumber));
        $this->assertLookupRequest($vatNumber);
    }

    public static function validVatNumbers(): array
    {
        return [
            'nine digits' => ['553557881'],
            'twelve digits' => ['948561936944'],
            'nine digits with leading zeros' => ['001234567'],
            'twelve digits with leading zeros' => ['001234567890'],
        ];
    }

    #[DataProvider('validConsultationNumbers')]
    public function testGetConsultationNumber(string $businessVatNumber, string $customerVatNumber): void
    {
        $expected = ['target' => ['vatNumber' => $customerVatNumber], 'consultationNumber' => 'reference'];
        $this->mock->append(new Response(200, [], json_encode($expected)));

        $this->assertSame($expected, $this->service->getConsultationNumber($businessVatNumber, $customerVatNumber));
        $this->assertLookupRequest($customerVatNumber . '/' . $businessVatNumber);
    }

    public static function validConsultationNumbers(): array
    {
        return [
            'nine and nine digits' => ['553557881', '961925638'],
            'nine and twelve digits' => ['553557881', '948561936944'],
            'twelve and nine digits' => ['948561936944', '961925638'],
            'twelve and twelve digits with leading zeros' => ['001234567890', '009876543210'],
        ];
    }

    #[DataProvider('invalidVatNumbers')]
    public function testVerifyVatNumberRejectsInvalidInputWithoutSendingRequest(string $vatNumber): void
    {
        $this->mock->append(new Response(200, [], '{}'));
        $result = $this->service->verifyVatNumber($vatNumber);

        $this->assertSame(['error' => 'VAT number must contain exactly 9 or 12 digits.'], $result);
        $this->assertSame([], $this->requests);
    }

    #[DataProvider('invalidVatNumbers')]
    public function testConsultationRejectsInvalidBusinessVatNumberWithoutSendingRequest(string $vatNumber): void
    {
        $this->mock->append(new Response(200, [], '{}'));
        $result = $this->service->getConsultationNumber($vatNumber, '961925638');

        $this->assertSame(['error' => 'VAT number must contain exactly 9 or 12 digits.'], $result);
        $this->assertSame([], $this->requests);
    }

    #[DataProvider('invalidVatNumbers')]
    public function testConsultationRejectsInvalidCustomerVatNumberWithoutSendingRequest(string $vatNumber): void
    {
        $this->mock->append(new Response(200, [], '{}'));
        $result = $this->service->getConsultationNumber('553557881', $vatNumber);

        $this->assertSame(['error' => 'VAT number must contain exactly 9 or 12 digits.'], $result);
        $this->assertSame([], $this->requests);
    }

    public static function invalidVatNumbers(): array
    {
        return [
            'reported traversal' => ['../../other-path'],
            'traversal after valid number' => ['553557881/../../../other-path'],
            'dot segment' => ['.'],
            'parent segment' => ['..'],
            'extra path segment' => ['553557881/961925638'],
            'backslash' => ['553557881\\..\\other-path'],
            'encoded traversal' => ['%2e%2e%2f%2e%2e%2fother-path'],
            'encoded slashes' => ['..%2f..%2fother-path'],
            'double encoded traversal' => ['%252e%252e%252fother-path'],
            'query string' => ['553557881?other=value'],
            'fragment' => ['553557881#other-path'],
            'absolute URL' => ['https://example.invalid/other-path'],
            'network path' => ['//example.invalid/other-path'],
            'CRLF' => ["553557881\r\nX-Test: injected"],
            'encoded CRLF' => ['553557881%0d%0aX-Test:injected'],
            'null byte' => ["553557881\0"],
            'trailing newline' => ["553557881\n"],
            'leading space' => [' 553557881'],
            'trailing space' => ['553557881 '],
            'country prefix' => ['GB553557881'],
            'non-ASCII digits' => ['５５３５５７８８１'],
            'empty' => [''],
            'eight digits' => ['12345678'],
            'ten digits' => ['1234567890'],
            'eleven digits' => ['12345678901'],
            'thirteen digits' => ['1234567890123'],
        ];
    }

    public function testHttpErrorsStillReturnAnErrorArray(): void
    {
        $this->mock->append(new Response(404, [], '{"code":"NOT_FOUND"}'));

        $result = $this->service->verifyVatNumber('553557881');

        $this->assertArrayHasKey('error', $result);
        $this->assertLookupRequest('553557881');
    }

    private function assertLookupRequest(string $vatSegments): void
    {
        $this->assertCount(1, $this->requests);
        $request = $this->requests[0]['request'];
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https://api.service.hmrc.gov.uk/organisations/vat/check-vat-number/lookup/' . $vatSegments, (string) $request->getUri());
        $this->assertSame('Bearer test-token', $request->getHeaderLine('Authorization'));
        $this->assertSame('application/vnd.hmrc.2.0+json', $request->getHeaderLine('Accept'));
    }
}
