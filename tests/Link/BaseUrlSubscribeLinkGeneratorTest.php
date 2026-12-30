<?php declare(strict_types = 1);

namespace Tests\Link;

use PHPUnit\Framework\Attributes\TestWith;
use Tests\SectionEnvironment;
use Tests\TestCase;
use WebChemistry\Emails\Common\Encoder;
use WebChemistry\Emails\Common\EncodeType;
use WebChemistry\Emails\Link\BaseUrlSubscribeLinkGenerator;
use WebChemistry\Emails\Link\DecodedResubscribeValue;
use WebChemistry\Emails\Link\DecodedUnsubscribeValue;
use WebChemistry\Emails\Section\Section;
use WebChemistry\Emails\Section\SectionCategory;

final class BaseUrlSubscribeLinkGeneratorTest extends TestCase
{

	use SectionEnvironment;

	private const UnsubscribeHash = 'v2.b.5596c5b409f6e5b5f8cfa56384690dbec4e357fcb533ee0f228970a8681242cfdGVzdEBleGFtcGxlLmNvbQ.bm90aWZpY2F0aW9ucw';
	private const CategoryUnsubscribeHash = 'v2.b.696b0737b9647a40621e340eaa38428f46516944eaf2e607679a856ff84080e1dGVzdEBleGFtcGxlLmNvbQ.bm90aWZpY2F0aW9ucw.YXJ0aWNsZQ';
	private const ResubscribeHash = 'v2.b.5b6fac58fc87166ce1fbf869c0080cca1ed9024ec24fa80abe9b19e6ed012df3dGVzdEBleGFtcGxlLmNvbQ.bm90aWZpY2F0aW9ucw';
	private const CategoryResubscribeHash = 'v2.b.2511a8f8dbea1c097047b973dc4eb23298f2432cfccb86f25c0e72dd48ad71a7dGVzdEBleGFtcGxlLmNvbQ.bm90aWZpY2F0aW9ucw.YXJ0aWNsZQ';

	/** Links taken from the version before v2, signed with this secret and the default type. */
	private const LegacySecret = 'kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';
	private const LegacyUnsubscribeLink = 'http://example.com?u=v1.s.3f0792d5f6e953bdff6dc1afccc4b9d609cf1bda11ec0fe3623b01cc8826c0d7dGVzdEBleGFtcGxlLmNvbQ.bm90aWZpY2F0aW9ucw.Y2ZjM2QxNjljYTRhOTM1NmQ0NjU';
	private const LegacyCategoryUnsubscribeLink = 'http://example.com?u=v1.s.024a0d493809264502dfef4a606a7e93b38b03142a82277b4e944529743ad557dGVzdEBleGFtcGxlLmNvbQ.bm90aWZpY2F0aW9ucw.YXJ0aWNsZQ.NzVjNGQxN2VjNjYzYzJlMGFjNDk';
	private const LegacyResubscribeLink = 'http://example.com?r=v1.s.00a41fffe87f75fb9c9b5b60dc3c042ecd066ff3c1da1269a50f3845dae975f6dGVzdEBleGFtcGxlLmNvbQ.bm90aWZpY2F0aW9ucw.MTljNzQzNjU1YWJiZTM5YjVkZDI';

	private BaseUrlSubscribeLinkGenerator $linkGenerator;

	private Encoder $encoder;

	protected function setUp(): void
	{
		$this->encoder = new Encoder('secret', EncodeType::Basic);
		$this->linkGenerator = $this->create('http://example.com');
	}

	#[TestWith(['http://example.com/unsubscribe', 'http://example.com/unsubscribe?'])]
	#[TestWith(['http://example.com/unsubscribe', 'http://example.com/unsubscribe?', 'article', self::CategoryUnsubscribeHash])]
	#[TestWith(['http://example.com/unsubscribe?', 'http://example.com/unsubscribe?'])]
	#[TestWith(['http://example.com/unsubscribe?id=12', 'http://example.com/unsubscribe?id=12&'])]
	#[TestWith(['http://example.com/unsubscribe?id=12&', 'http://example.com/unsubscribe?id=12&'])]
	public function testUnsubscribe(string $baseUrl, string $expectedBaseUrl, string $category = SectionCategory::Global,string $hashToExpect = self::UnsubscribeHash): void
	{
		$linkGenerator = $this->create($baseUrl);

		$link = $linkGenerator->unsubscribe($this->firstEmail, 'notifications', $category);

		$this->assertNotNull($link);

		$this->assertSame($expectedBaseUrl . 'u=' . $hashToExpect, $link);
	}

	#[TestWith(['http://example.com/resubscribe', 'http://example.com/resubscribe?'])]
	#[TestWith(['http://example.com/resubscribe', 'http://example.com/resubscribe?', 'article', self::CategoryResubscribeHash])]
	#[TestWith(['http://example.com/resubscribe?', 'http://example.com/resubscribe?'])]
	#[TestWith(['http://example.com/resubscribe?id=12', 'http://example.com/resubscribe?id=12&'])]
	#[TestWith(['http://example.com/resubscribe?id=12&', 'http://example.com/resubscribe?id=12&'])]
	public function testResubscribe(string $baseUrl, string $expectedBaseUrl, string $category = SectionCategory::Global, string $hashToExpect = self::ResubscribeHash): void
	{
		$linkGenerator = $this->create($baseUrl);

		$link = $linkGenerator->resubscribe($this->firstEmail, 'notifications', $category);

		$this->assertNotNull($link);

		$this->assertSame($expectedBaseUrl . 'r=' . $hashToExpect, $link);
	}

	private function create(string $baseUrl): BaseUrlSubscribeLinkGenerator
	{
		return new BaseUrlSubscribeLinkGenerator($baseUrl, $this->sections, $this->encoder);
	}

	public function testUnsubscribeAllCategories(): void
	{
		$link = $this->linkGenerator->unsubscribe($this->firstEmail, 'section', 'category');

		$this->assertNotNull($link);

		$this->assertEquals(new DecodedUnsubscribeValue($this->firstEmail, 'section', SectionCategory::Global), $this->linkGenerator->load($link));
	}

	#[TestWith([SectionCategory::Global])]
	#[TestWith(['article'])]
	public function testLoadUnsubscribe(string $category): void
	{
		$link = $this->linkGenerator->unsubscribe($this->firstEmail, 'notifications', $category);

		$this->assertNotNull($link);

		$this->assertEquals(new DecodedUnsubscribeValue($this->firstEmail, 'notifications', $category), $this->linkGenerator->load($link));
	}

	public function testUnsubscribeNotUnsubscribable(): void
	{
		$this->assertNull($this->linkGenerator->unsubscribe($this->firstEmail, Section::Essential));
	}

	#[TestWith([SectionCategory::Global])]
	#[TestWith(['article'])]
	public function testLoadResubscribe(string $category): void
	{
		$link = $this->linkGenerator->resubscribe($this->firstEmail, 'notifications', $category);

		$this->assertNotNull($link);
		$this->assertEquals(new DecodedResubscribeValue($this->firstEmail, 'notifications', $category), $this->linkGenerator->load($link));
	}

	public function testResubscribeNotUnsubscribable(): void
	{
		$this->assertNull($this->linkGenerator->resubscribe($this->firstEmail, Section::Essential));
	}

	public function testUnsubscribeLinkDoesNotResubscribeAndViceVersa(): void
	{
		$unsubscribeLink = $this->linkGenerator->unsubscribe($this->firstEmail, 'notifications');
		$resubscribeLink = $this->linkGenerator->resubscribe($this->firstEmail, 'notifications');

		$this->assertNotNull($unsubscribeLink);
		$this->assertNotNull($resubscribeLink);
		$this->assertNull($this->linkGenerator->load(str_replace('?u=', '?r=', $unsubscribeLink)));
		$this->assertNull($this->linkGenerator->load(str_replace('?r=', '?u=', $resubscribeLink)));
	}

	#[TestWith([self::LegacyUnsubscribeLink, SectionCategory::Global])]
	#[TestWith([self::LegacyCategoryUnsubscribeLink, 'article'])]
	public function testUnsubscribeLinkIssuedBeforeV2StillWorks(string $link, string $category): void
	{
		$this->encoder = new Encoder(self::LegacySecret);

		$this->assertEquals(
			new DecodedUnsubscribeValue($this->firstEmail, 'notifications', $category),
			$this->create('http://example.com')->load($link),
		);
	}

	public function testResubscribeLinkIssuedBeforeV2IsRefused(): void
	{
		$this->encoder = new Encoder(self::LegacySecret);
		$linkGenerator = $this->create('http://example.com');

		$this->assertNull($linkGenerator->load(self::LegacyResubscribeLink));
		// An old unsubscribe link must not turn into a resubscribe one either.
		$this->assertNull($linkGenerator->load(str_replace('?u=', '?r=', self::LegacyUnsubscribeLink)));
	}

}
