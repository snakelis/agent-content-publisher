<?php

namespace App\Services\Business;

use App\Support\Business\BusinessException;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use League\Flysystem\FilesystemException;

class ManuscriptService
{
    public function prepare(Request $request, int $account, ?array $previous = null): array
    {
        $assets = $previous ?? [];
        $preview = null;
        foreach (['word', 'cover'] as $kind) {
            if (! $request->hasFile($kind)) {
                continue;
            }
            /** @var UploadedFile $file */
            $file = $request->file($kind);
            $extension = strtolower($file->getClientOriginalExtension());
            if ($kind === 'word') {
                if ($extension !== 'docx') {
                    throw new BusinessException('unsupported_media_type', '只支持 DOCX 正文，不支持旧 DOC 格式。', 415);
                }
                if ($file->getSize() > 15 * 1024 * 1024) {
                    throw ValidationException::withMessages(['word' => '请上传有效 DOCX，最大 15 MiB。']);
                }
                try {
                    $preview = app(DocxReader::class)->read($file->getRealPath());
                    if (trim($preview['text']) === '' && $preview['image_count'] === 0) {
                        throw new DomainException('正文为空。');
                    }
                } catch (DomainException $e) {
                    throw ValidationException::withMessages(['word' => $e->getMessage()]);
                }
            } else {
                if (! in_array($extension, ['png', 'jpg', 'jpeg', 'webp'], true)) {
                    throw new BusinessException('unsupported_media_type', '封面只支持 PNG/JPEG/WebP。', 415);
                }
                $size = @getimagesize($file->getRealPath());
                if (! $size
                    || ! in_array($size['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)
                    || $size[0] * $size[1] > 40000000 || $file->getSize() > 8 * 1024 * 1024) {
                    throw ValidationException::withMessages(['cover' => '封面必须为有效 PNG/JPEG/WebP，最大 8 MiB、4000 万像素。']);
                }
            }
        }
        foreach (['word', 'cover'] as $kind) {
            if ($file = $request->file($kind)) {
                try {
                    $path = $file->store('publisher/accounts/'.$account, 'local');
                } catch (FilesystemException $e) {
                    Log::error('稿件私有存储失败。', ['account_id' => $account, 'asset_kind' => $kind, 'exception' => $e]);
                    throw new BusinessException('service_unavailable', '稿件文件无法保存，请检查服务器私有存储目录权限或磁盘空间后重试。', 503);
                }
                if (! is_string($path) || $path === '') {
                    throw new BusinessException('service_unavailable', '稿件文件未保存成功，请稍后重试。', 503);
                }
                $request->attributes->get('publisher_files')->paths[] = $path;
                $assets[$kind] = [
                    'path' => $path, 'name' => mb_substr(basename($file->getClientOriginalName()), 0, 255),
                    'mime' => $kind === 'word' ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : getimagesize($file->getRealPath())['mime'],
                    'size' => $file->getSize(), 'sha256' => hash_file('sha256', $file->getRealPath()),
                ];
            }
        }

        return [$assets, $preview];
    }

    public function discard(array $assets): void
    {
        foreach ($assets as $asset) {
            if (isset($asset['path'])) {
                Storage::disk('local')->delete($asset['path']);
            }
        }
    }
}
