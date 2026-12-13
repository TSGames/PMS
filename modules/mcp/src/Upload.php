<?php

namespace Pms\Modules\Mcp;

/**
 * Picture upload over plain HTTP: module.php?m=mcp&e=upload.
 *
 * For clients that have the picture as a file (curl from a shell): the
 * file travels as multipart form data instead of as Base64 inside a tool
 * call, which would pass through the model and be far too large for a
 * photo. Same token, same checks and the same result as the tool
 * upload_image; needs the level "write".
 *
 *   curl -H "Authorization: Bearer $TOKEN" -F image=@foto.jpg "…/module.php?m=mcp&e=upload"
 */
final class Upload
{
    public static function handle(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            Rpc::plain(405, 'Nur POST');
        }
        $token = Rpc::authenticate();
        if ((int)$token->level < Tokens::WRITE) {
            Rpc::json(['error' => 'Dieses Token darf nur lesen.'], 403);
        }

        $file = $_FILES['image'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
            Rpc::json(['error' => 'Das Bild ist nicht angekommen (Feld "image", zu groß?).'], 400);
        }
        if ((int)$file['size'] > Tools::MAX_IMAGE_BYTES) {
            Rpc::json(['error' => 'Das Bild ist zu groß (höchstens ' . (int)(Tools::MAX_IMAGE_BYTES / 1_000_000) . ' MB).'], 413);
        }

        $name = is_string($_POST['filename'] ?? null) && $_POST['filename'] !== '' ? $_POST['filename'] : (string)$file['name'];
        try {
            Rpc::json(Tools::storeImageFile($token, (string)$file['tmp_name'], $name, 'upload_image'));
        } catch (ToolError $error) {
            Rpc::json(['error' => $error->getMessage()], 422);
        }
    }
}
