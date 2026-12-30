<?php
namespace josemmo\Verifactu\Tests\Services;

use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use josemmo\Verifactu\Exceptions\AeatException;
use josemmo\Verifactu\Models\ComputerSystem;
use josemmo\Verifactu\Models\Records\CancellationRecord;
use josemmo\Verifactu\Models\Records\FiscalIdentifier;
use josemmo\Verifactu\Models\Records\InvoiceIdentifier;
use josemmo\Verifactu\Services\AeatClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AeatClientTest extends TestCase {
    private MockHandler $mockHandler;
    private AeatClient $client;

    /**
     * @return array<string, array{boolean, boolean, ?string, string}> PHPUnit provider
     */
    public static function endpointProvider(): array {
        return [
            'test, sign, voluntary'   => [false, false, null,     'https://prewww1.aeat.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/VerifactuSOAP'],
            'test, sign, requirement' => [false, false, 'REF123', 'https://prewww1.aeat.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/RequerimientoSOAP'],
            'test, seal, voluntary'   => [false, true,  null,     'https://prewww10.aeat.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/VerifactuSOAP'],
            'test, seal, requirement' => [false, true,  'REF123', 'https://prewww10.aeat.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/RequerimientoSOAP'],
            'prod, sign, voluntary'   => [true,  false, null,     'https://www1.agenciatributaria.gob.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/VerifactuSOAP'],
            'prod, sign, requirement' => [true,  false, 'REF123', 'https://www1.agenciatributaria.gob.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/RequerimientoSOAP'],
            'prod, seal, voluntary'   => [true,  true,  null,     'https://www10.agenciatributaria.gob.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/VerifactuSOAP'],
            'prod, seal, requirement' => [true,  true,  'REF123', 'https://www10.agenciatributaria.gob.es/wlpl/TIKE-CONT/ws/SistemaFacturacion/RequerimientoSOAP'],
        ];
    }

    protected function setUp(): void {
        $this->mockHandler = new MockHandler();

        // Build HTTP client
        $httpClient = new Client([
            'handler' => HandlerStack::create($this->mockHandler),
        ]);

        // Build computer system
        $system = new ComputerSystem();
        $system->vendorName = 'Perico de los Palotes, S.A.';
        $system->vendorNif = 'A00000000';
        $system->name = 'Test SIF';
        $system->id = 'XX';
        $system->version = '0.0.1';
        $system->installationNumber = 'ABC0123';
        $system->onlySupportsVerifactu = true;
        $system->supportsMultipleTaxpayers = true;
        $system->hasMultipleTaxpayers = false;
        $system->validate();

        // Build AEAT client
        $taxpayer = new FiscalIdentifier('Perico de los Palotes, S.A.', 'A00000000');
        $this->client = new AeatClient($system, $taxpayer, $httpClient);
    }

    /**
     * Get mocked record
     *
     * @return CancellationRecord Record instance
     */
    private function getMockedRecord(): CancellationRecord {
        $record = new CancellationRecord();
        $record->invoiceId = new InvoiceIdentifier('89890001K', 'TEST123', new DateTimeImmutable('2025-12-10'));
        $record->previousInvoiceId = new InvoiceIdentifier('89890001K', 'TEST122', new DateTimeImmutable('2025-12-08'));
        $record->previousHash = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
        $record->hashedAt = new DateTimeImmutable();
        $record->hash = $record->calculateHash();
        $record->validate();
        return $record;
    }

    public function testThrowsExceptionForMalformedXmlResponse(): void {
        $this->expectException(AeatException::class);
        $this->expectExceptionMessageMatches('/^Failed to parse XML response$/');
        $this->mockHandler->append(new Response(200, [], '<element>Malformed XML</notClosingElement>'));
        $record = $this->getMockedRecord();
        $this->client->send([$record])->wait();
    }

    public function testThrowsExceptionForUnexpectedXmlResponse(): void {
        $this->expectException(AeatException::class);
        $this->expectExceptionMessageMatches('/^Missing <tikR:RespuestaRegFactuSistemaFacturacion \/> element from response$/');
        $this->mockHandler->append(new Response(401, [], '<html><body>Unauthorized</body></html>'));
        $record = $this->getMockedRecord();
        $this->client->send([$record])->wait();
    }

    public function testThrowsExceptionOnConnectionError(): void {
        $this->expectException(ConnectException::class);
        $this->expectExceptionMessageMatches('/^Exception message$/');
        $this->mockHandler->append(new ConnectException('Exception message', new Request('GET', 'test')));
        $record = $this->getMockedRecord();
        $this->client->send([$record])->wait();
    }

    #[DataProvider('endpointProvider')]
    public function testUsesTheRightEndpoint(
        bool $isProduction,
        bool $isEntitySeal,
        ?string $requirementReference,
        string $expectedUri,
    ): void {
        $response = <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <env:Envelope xmlns:env="http://schemas.xmlsoap.org/soap/envelope/" xmlns:tikR="https://www2.agenciatributaria.gob.es/static_files/common/internet/dep/aplicaciones/es/aeat/tike/cont/ws/RespuestaSuministro.xsd">
            <env:Header/>
            <env:Body>
                <tikR:RespuestaRegFactuSistemaFacturacion>
                    <tikR:TiempoEsperaEnvio>60</tikR:TiempoEsperaEnvio>
                    <tikR:EstadoEnvio>Correcto</tikR:EstadoEnvio>
                </tikR:RespuestaRegFactuSistemaFacturacion>
            </env:Body>
        </env:Envelope>
        XML;
        $this->mockHandler->append(new Response(200, [], $response));
        $this->client->setProduction($isProduction);
        $this->client->setEntitySeal($isEntitySeal);
        $this->client->setRequirementReference($requirementReference);
        $record = $this->getMockedRecord();
        $this->client->send([$record])->wait();
        $request = $this->mockHandler->getLastRequest();
        $this->assertNotNull($request);
        $this->assertEquals($expectedUri, (string) $request->getUri());
    }
}
