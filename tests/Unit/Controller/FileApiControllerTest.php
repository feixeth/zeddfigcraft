<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Tests\Unit\Controller;

use OCA\ZeddFigCraft\Controller\FileApiController;
use OCA\ZeddFigCraft\Service\AppSettings;
use OCA\ZeddFigCraft\Service\FileAccess;
use OCA\ZeddFigCraft\Service\FileLocks;
use OCA\ZeddFigCraft\Service\FileNames;
use OCA\ZeddFigCraft\Service\RequestBody;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class FileApiControllerTest extends TestCase {
	private IRequest&MockObject $request;
	private FileAccess&MockObject $files;
	private AppSettings&MockObject $settings;
	private string $bodyFile;
	/** @var array<string, string> */
	private array $headers = [];

	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->request->method('getHeader')->willReturnCallback(fn (string $name): string => $this->headers[$name] ?? '');
		$this->files = $this->createMock(FileAccess::class);
		$this->files->method('meta')->willReturnCallback(static fn (string $uid, File $file): array => ['etag' => $file->getEtag(), 'name' => $file->getName()]);
		$this->settings = $this->createMock(AppSettings::class);
		$this->settings->method('maxFileBytes')->willReturn(1024);
		$this->bodyFile = (string)tempnam(sys_get_temp_dir(), 'zfc-api');
	}

	protected function tearDown(): void {
		unlink($this->bodyFile);
	}

	private function controller(string $body = "PK\x03\x04rest"): FileApiController {
		file_put_contents($this->bodyFile, $body);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$validator = $this->createMock(IFilenameValidator::class);
		$validator->method('isFilenameValid')->willReturn(true);
		return new FileApiController(
			$this->request, $session, $this->files, new FileNames($validator), $this->settings,
			new RequestBody($this->bodyFile), $this->createMock(FileLocks::class), $this->createMock(LoggerInterface::class),
		);
	}

	private function file(string $etag = 'e1', bool $updateable = true, string $name = 'Poster.figcraft'): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getEtag')->willReturn($etag);
		$file->method('getName')->willReturn($name);
		$file->method('isUpdateable')->willReturn($updateable);
		return $file;
	}

	public function testEtagsLoseQuotesAndTheWeakMarker(): void {
		$this->assertSame('abc', FileApiController::etag('"abc"'));
		$this->assertSame('abc', FileApiController::etag(' W/"abc" '));
		$this->assertSame('abc', FileApiController::etag('abc'));
		$this->assertSame('', FileApiController::etag(''));
	}

	public function testAWriteNeedsIfMatch(): void {
		$file = $this->file();
		$file->expects($this->never())->method('putContent');
		$this->files->method('find')->willReturn($file);
		$this->assertSame(428, $this->controller()->write(7)->getStatus());
	}

	public function testAStaleEtagIsAConflictWithTheCurrentFile(): void {
		$this->headers['If-Match'] = '"old"';
		$file = $this->file('new');
		$file->expects($this->never())->method('putContent');
		$this->files->method('find')->willReturn($file);

		$response = $this->controller()->write(7);

		$this->assertSame(409, $response->getStatus());
		$this->assertSame('new', $response->getData()['file']['etag']);
	}

	public function testAReadOnlyFileIsRefusedBeforeItsEtag(): void {
		$this->headers['If-Match'] = '"old"';
		$this->files->method('find')->willReturn($this->file('new', false));
		$this->assertSame(403, $this->controller()->write(7)->getStatus());
	}

	public function testAMatchingWriteReplacesTheContent(): void {
		$this->headers['If-Match'] = '"e1"';
		$file = $this->file('e1');
		$file->expects($this->once())->method('putContent')->with($this->callback(
			static fn ($stream): bool => is_resource($stream) && stream_get_contents($stream) === "PK\x03\x04rest",
		));
		$this->files->method('find')->willReturn($file);
		$this->assertSame(200, $this->controller()->write(7)->getStatus());
	}

	public function testGarbageNeverReplacesADocument(): void {
		$this->headers['If-Match'] = '"e1"';
		$file = $this->file('e1');
		$file->expects($this->never())->method('putContent');
		$this->files->method('find')->willReturn($file);
		$this->assertSame('not_a_document', $this->controller('<html>')->write(7)->getData()['error']);
	}

	public function testTheRawJsonFormIsADocument(): void {
		$this->headers['If-Match'] = '"e1"';
		$file = $this->file('e1', true, 'design.json');
		$file->expects($this->once())->method('putContent');
		$this->files->method('find')->willReturn($file);
		$this->assertSame(200, $this->controller("\xEF\xBB\xBF\n {\"format\":\"figcraft\"}")->write(7)->getStatus());
	}

	public function testAnAnnouncedBodyOverTheLimitIsRefusedUnread(): void {
		$this->headers['If-Match'] = '"e1"';
		$this->headers['Content-Length'] = '2048';
		$this->files->method('find')->willReturn($this->file('e1'));
		$this->assertSame(413, $this->controller()->write(7)->getStatus());
	}

	public function testABodyOverTheLimitIsRefusedWhateverItAnnounces(): void {
		$this->headers['If-Match'] = '"e1"';
		$this->files->method('find')->willReturn($this->file('e1'));
		$this->assertSame(413, $this->controller("PK\x03\x04" . str_repeat('x', 2048))->write(7)->getStatus());
	}

	public function testALockedFileIs423(): void {
		$this->headers['If-Match'] = '"e1"';
		$file = $this->file('e1');
		$file->method('putContent')->willThrowException(new LockedException('/x'));
		$this->files->method('find')->willReturn($file);
		$this->assertSame(423, $this->controller()->write(7)->getStatus());
	}

	public function testCreateNeverOverwrites(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('isCreatable')->willReturn(true);
		$folder->method('getNonExistingName')->with('Poster.figcraft')->willReturn('Poster (2).figcraft');
		$folder->expects($this->once())->method('newFile')->with('Poster (2).figcraft')->willReturn($this->file('e9', true, 'Poster (2).figcraft'));
		$this->files->method('findFolder')->willReturn($folder);

		$response = $this->controller()->create(3, 'Poster.figcraft', 'document');

		$this->assertSame(201, $response->getStatus());
		$this->assertSame('Poster (2).figcraft', $response->getData()['name']);
	}

	public function testCreateChecksKindNameAndRights(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('isCreatable')->willReturn(false);
		$folder->expects($this->never())->method('newFile');
		$this->files->method('findFolder')->willReturn($folder);
		$controller = $this->controller();

		$this->assertSame('bad_kind', $controller->create(3, 'a.png', 'overwrite')->getData()['error']);
		$this->assertSame('bad_name', $controller->create(3, '../a.png', 'export')->getData()['error']);
		$this->assertSame('bad_name', $controller->create(3, 'a.png', 'document')->getData()['error']);
		$this->assertSame(403, $controller->create(3, 'a.png', 'export')->getStatus());
	}

	public function testAnEmptyFileReadsAsZeroBytes(): void {
		$file = $this->file('e0');
		$file->method('getSize')->willReturn(0);
		$file->expects($this->never())->method('fopen');
		$this->files->method('find')->willReturn($file);

		$response = $this->controller()->read(7);

		// not a StreamResponse: Nextcloud answers 400 for an empty stream (headers: tests/api.sh)
		$this->assertInstanceOf(DataDisplayResponse::class, $response);
		$this->assertSame(200, $response->getStatus());
		$this->assertSame('', $response->getData());
	}

	public function testNothingOutsideTheUsersViewIsFound(): void {
		$this->files->method('find')->willReturn(null);
		$this->files->method('findFolder')->willReturn(null);
		$controller = $this->controller();
		$this->assertSame(404, $controller->read(7)->getStatus());
		$this->assertSame(404, $controller->meta(7)->getStatus());
		$this->assertSame(404, $controller->write(7)->getStatus());
		$this->assertSame(404, $controller->create(3, 'a.png', 'export')->getStatus());
	}
}
