<?php

use Everblock\Tools\Entity\Block;
use Everblock\Tools\Revision\BlockSnapshot;
use Everblock\Tools\Service\EverblockPreviewToken;
use Everblock\Tools\Service\EverblockSignedToken;
use PHPUnit\Framework\TestCase;

final class PreviewTokenRevisionTest extends TestCase
{
    private const NOW = 1800000000;

    protected function setUp(): void
    {
        everblock_test_reset();
    }

    public function testTokenWithoutRevisionIsUnchanged(): void
    {
        $parameters = EverblockPreviewToken::buildLinkParameters(7, 1, 2, 3, self::NOW);

        // Signature computed with the payload the module used before revisions existed.
        $legacy = EverblockSignedToken::sign(
            'preview',
            ['id_everblock' => 7, 'id_shop' => 1, 'id_lang' => 2, 'id_employee' => 3],
            $parameters[EverblockPreviewToken::PARAM_EXPIRES],
            $parameters[EverblockPreviewToken::PARAM_NONCE]
        );

        $this->assertNotSame('', $legacy);
        $this->assertSame($legacy, $parameters[EverblockPreviewToken::PARAM_TOKEN]);
        $this->assertArrayNotHasKey(EverblockPreviewToken::PARAM_REVISION, $parameters);
        $this->assertTrue(EverblockPreviewToken::verify(
            7,
            1,
            2,
            3,
            $parameters[EverblockPreviewToken::PARAM_EXPIRES],
            $parameters[EverblockPreviewToken::PARAM_NONCE],
            $legacy
        ));
    }

    public function testRevisionLinkCarriesAndVerifiesTheRevision(): void
    {
        $parameters = EverblockPreviewToken::buildLinkParameters(7, 1, 2, 3, self::NOW, 5);

        $this->assertSame(5, $parameters[EverblockPreviewToken::PARAM_REVISION]);
        $this->assertTrue($this->verify($parameters, 5));
    }

    public function testRevisionIsPartOfSignature(): void
    {
        $parameters = EverblockPreviewToken::buildLinkParameters(7, 1, 2, 3, self::NOW, 5);

        $this->assertFalse($this->verify($parameters, 6));
        $this->assertFalse($this->verify($parameters, 0));
    }

    public function testRevisionZeroCannotBeUpgradedToRevision(): void
    {
        $parameters = EverblockPreviewToken::buildLinkParameters(7, 1, 2, 3, self::NOW);

        $this->assertTrue($this->verify($parameters, 0));
        $this->assertFalse($this->verify($parameters, 5));
    }

    public function testRevisionStateIsAppliedWithoutTouchingIdentityNorBookkeepingKey(): void
    {
        $live = new Block();
        $live->id = 12;
        $live->id_everblock = 12;
        $live->id_shop = 2;
        $live->name = 'Live';
        $live->content = [1 => '<p>live</p>'];

        $snapshot = BlockSnapshot::fromBlock($live);
        $snapshot['name'] = 'Draft';
        $snapshot['content'] = ['1' => '<p>draft</p>'];
        $snapshot['id_shop'] = 99;
        $snapshot['_base_revision'] = 4;

        $previewed = BlockSnapshot::applyRevisionTo([
            'data' => BlockSnapshot::encode($snapshot),
            'data_version' => BlockSnapshot::DATA_VERSION,
        ], clone $live);

        $this->assertSame('Draft', $previewed->name);
        $this->assertSame([1 => '<p>draft</p>'], $previewed->content);
        $this->assertSame(12, $previewed->id);
        $this->assertSame(2, $previewed->id_shop);
        $this->assertSame('Live', $live->name);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function verify(array $parameters, int $idRevision): bool
    {
        return EverblockPreviewToken::verify(
            (int) $parameters[EverblockPreviewToken::PARAM_BLOCK],
            (int) $parameters[EverblockPreviewToken::PARAM_SHOP],
            (int) $parameters[EverblockPreviewToken::PARAM_LANG],
            (int) $parameters[EverblockPreviewToken::PARAM_EMPLOYEE],
            (int) $parameters[EverblockPreviewToken::PARAM_EXPIRES],
            (string) $parameters[EverblockPreviewToken::PARAM_NONCE],
            (string) $parameters[EverblockPreviewToken::PARAM_TOKEN],
            $idRevision
        );
    }
}
