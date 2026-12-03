<?php

namespace App\Models;

use App\Exceptions\PersonalDriveExceptions\ShareFileException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\DB;
use Throwable;

class Share extends Model
{
    use HasFactory;

    protected $appends = ['expiry_time'];

    protected $fillable = ['slug', 'password', 'expiry', 'public_path', 'direct'];

    protected $casts = [
        'expiry' => 'integer',
        'direct' => 'boolean',
    ];

    public static function add(
        ?string $slug = '',
        ?string $password = '',
        ?string $expiry = '',
        ?string $publicPath = '',
        bool $direct = false,
    ): self {
        try {
            return static::create(
                [
                'slug' => $slug,
                'password' => $password,
                'expiry' => $expiry ? (int) $expiry : null,
                'public_path' => $publicPath,
                'direct' => $direct,
                ]
            );
        } catch (Throwable $e) {
            throw ShareFileException::couldNotShare();
        }
    }


    public static function getAllUnExpiredQuery(): Builder
    {
        return static::with(['sharedFiles.localFile:id,filename'])
            ->where(
                function ($query) {
                    $query->whereNull('expiry')
                        ->orWhereRaw("datetime(created_at, '+' || expiry || ' days') > datetime('now')");
                }
            )
            ->orderBy('created_at', 'desc');
    }

    public static function getAllUnExpired(): Collection
    {
        return static::getAllUnExpiredQuery()->get();
    }


    public static function whereBySlug(string $slug): Builder
    {
        return Share::where('slug', $slug);
    }

    public static function whereById(int $id): Builder
    {
        return Share::where('id', $id);
    }

    public static function getFilenamesBySlug(string $slug): Collection
    {
        return Share::where('slug', $slug)
            ->firstOrFail()
            ->localFiles()
            ->get();
    }

    public function localFiles(): HasManyThrough
    {
        return $this->hasManyThrough(LocalFile::class, SharedFile::class, 'share_id', 'id', 'id', 'file_id');
    }

    /**
     * Directly shared folders with this name. A guest path below the share
     * root always starts with the name of one of them.
     *
     * Read from the shared files, not from the stored `public_path` column:
     * that column is written once when the share is created, goes stale when
     * a shared item or one of its parent folders is renamed or moved, and
     * cannot describe a share whose items come from different folders.
     */
    public function sharedFoldersNamed(string $name): Collection
    {
        return $this->localFiles()
            ->where('local_files.filename', $name)
            ->where('local_files.is_dir', true)
            ->orderBy('local_files.id')
            ->get();
    }

    public static function getFilenamesByPath(int $shareID, string $path): Collection
    {
        return LocalFile::where('public_path', $path)
            ->whereExists(
                function ($query) use ($shareID) {
                    self::getLimitByShareQuery($query, $shareID);
                }
            )
            ->get();
    }

    public static function getFilenamesByIds(int $shareID, array $ids): Collection
    {
        return LocalFile::whereIn('id', $ids)
            ->whereExists(
                function ($query) use ($shareID) {
                    self::getLimitByShareQuery($query, $shareID);
                }
            )
            ->get();
    }

    public function getExpiryTimeAttribute(): string
    {
        return $this->created_at->addDays($this->expiry)->format('jS M Y g:i A');
    }

    public function sharedFiles(): HasMany
    {
        return $this->hasMany(SharedFile::class);
    }


    public static function getLimitByShareQuery($query, int $shareID): void
    {
        $sharedPath = "l.public_path ||
           CASE WHEN l.public_path <> '' THEN '/' ELSE '' END ||
           l.filename";
        $query->select(DB::raw(1))
            ->from('local_files AS l')
            ->join('shared_files AS sf', 'l.id', '=', 'sf.file_id')
            ->join('shares AS s', 'sf.share_id', '=', 's.id')
            ->where('s.id', $shareID)
            ->whereRaw(
                "( (local_files.id = sf.file_id)
                   OR (
                     l.is_dir = true
                     AND instr(
                         local_files.public_path || '/',
                         ($sharedPath) || '/'
                     ) = 1
                 )
                )"
            )
            ->limit(1);
    }
}
