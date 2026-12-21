<?php
declare(strict_types=1);

namespace Signera\Tests;

use Signera\Db;
use Signera\Documents;

/** Scenario 15: den som bara ska signera betalar aldrig och påverkas inte av betalningsfunktionen. */
final class SignerFlowTest extends TestCase
{
    /** Plockar ut signeringslänkens token ur det mejl som gick till undertecknaren. */
    private function tokenFor(string $email): string
    {
        foreach (array_reverse($this->mails) as $mail) {
            if ($mail['template'] === 'sign_request' && $mail['to'] === $email) {
                return basename((string) parse_url($mail['data']['link'], PHP_URL_PATH));
            }
        }
        $this->fail("Inget signeringsmejl till $email");
    }

    public function testSignerOfAPaidDocumentSignsWithoutAnyPayment(): void
    {
        $owner = $this->makeUser('paid');
        $doc = $this->makeDocument($owner);
        $this->payFully($owner, $doc);
        $paymentsBefore = $this->paymentCount();

        [$signer, $document] = Documents::byToken($this->tokenFor('signer1@example.se'));
        $this->assertSame('pending', $document['status']);
        Documents::sign($signer);

        $this->assertSame('signed', $this->reload($signer, 'signers')['status']);
        $this->assertSame($paymentsBefore, $this->paymentCount(), 'Undertecknaren skapar eller kräver ingen betalning');
        $this->assertSame(0, (int) Db::one('SELECT COUNT(*) AS n FROM payments WHERE user_id NOT IN (?)', [$owner['id']])['n']);
    }

    public function testSignerOfAFreeDocumentIsUnaffectedByPaymentsBeingEnabled(): void
    {
        $free = $this->makeUser('free');
        $doc = $this->makeDocument($free);

        [$signer] = Documents::byToken($this->tokenFor('signer2@example.se'));
        Documents::sign($signer);

        $this->assertSame('signed', $this->reload($signer, 'signers')['status']);
        $this->assertSame(0, $this->paymentCount());
    }

    public function testNobodyCanSignAnUnpaidDraft(): void
    {
        $owner = $this->makeUser('paid');
        $doc = $this->makeDocument($owner);
        $signer = Documents::signers((int) $doc['id'])[0];

        $this->assertSame([], array_filter($this->mails, fn ($m) => $m['template'] === 'sign_request'), 'Inga länkar har skickats');
        Documents::sign($signer); // även med ett direktanrop

        $this->assertSame('pending', $this->reload($signer, 'signers')['status']);
        $this->assertSame('draft', $this->reload($doc, 'documents')['status']);
    }
}
