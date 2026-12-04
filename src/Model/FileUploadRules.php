<?php

declare(strict_types=1);

namespace ADT\FancyAdmin\Model;

class FileUploadRules
{
	public const int MAX_FILE_SIZE = 10 * 1024 * 1024; // 10 MB

	public const array ALLOWED_MIME_TYPES = [
		'image/jpeg',
		'image/png',
		'image/gif',
		'image/webp',
		'image/svg+xml',
		'application/pdf',
		'application/msword',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'application/vnd.ms-excel',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'text/csv',
		'text/plain',
		'application/zip',
	];

	/**
	 * Soubory z editoru (summernote) se ukladaji do verejneho adresare a serviruji z originu aplikace, takze
	 * nesmi byt nic, co prohlizec spusti: bez SVG (muze nest skript) a s priponou podle obsahu souboru, ne podle
	 * jmena od uzivatele (HTML rozpoznane jako text/plain by se jinak ulozilo jako .html).
	 *
	 * @var array<string, string> MIME typ obsahu => pripona ulozeneho souboru
	 */
	public const array EDITOR_EXTENSIONS = [
		'image/jpeg' => 'jpg',
		'image/png' => 'png',
		'image/gif' => 'gif',
		'image/webp' => 'webp',
		'application/pdf' => 'pdf',
		'application/msword' => 'doc',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
		'application/vnd.ms-excel' => 'xls',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
		'text/csv' => 'csv',
		'text/plain' => 'txt',
		'application/zip' => 'zip',
	];
}
