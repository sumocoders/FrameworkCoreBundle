# Brief: upload form types break Doctrine change detection

Source: ActiveCollab task #458 (project 533, task 265870), found in learntshapedacademycom task #36
(MR northdigital/learntshapedacademycom!113, commits `08080ffa` and `5cb309eb`).

## Problem

Since Doctrine ORM 3.8, Doctrine compares value objects by their database value instead of by identity.
`ImageType` and `FileType` break that in two ways:

- `AbstractFile::setFile()` clears `fileName` on `$this` before it returns a clone. The form's PropertyAccessor
  ignores the return value, so the form mutates the instance Doctrine keeps as the original value. The remove
  checkbox (`markForDeletion()`) does the same.
- A new upload only gets its file name in `PreUpdate`, after Doctrine computed the change set.

Old and new value then both convert to an empty string, Doctrine skips the column, and `PostUpdate` still deletes
the current file. The entity ends up on its fallback image.

The learn project works around it with an app-level `FileUploadChangeDetectionExtension`. The fix belongs here.

## Requirements

- The form must never mutate the value object instance Doctrine holds as the original.
- A new upload must carry its generated file name before the flush, also when the entity had no file yet.
- Cover image and file types with unit tests.
- Correct the docs that claim `setFile()` does not mutate in place.

## Decisions

| Decision | Choice |
|---|---|
| Where to fix | The existing `CallbackTransformer` of `ImageType` and `FileType`, no new listeners |
| `UPGRADE.md` entry | No, release notes cover it |
| Blog post | Out of scope |

## Plan of phase 1

1. `transform()` returns `clone $value`, so form children edit a copy.
2. `reverseTransform()` calls `prepareToUpload()` when `hasFile()`, before the existing `return clone`.
3. Add `tests/Unit/Form/Type/UploadTypeChangeDetectionTest.php` for both types: replace an existing file, remove
   an existing file, upload onto an empty value.
4. Fix the `setFile()` paragraph in `docs/uploading-files.md` Internals, add a pointer and a troubleshooting line
   in `docs/uploading-images.md`.
5. Run phpunit, phpstan, phpcs and mago on the changed files.

Commits:

1. `docs: add brief for upload type change detection`
2. `fix: keep Doctrine's original value intact in ImageType and FileType`
3. `docs: explain how the upload form types keep change detection working`

## Outcome of phase 1

- `transform()` clones, `reverseTransform()` calls `prepareToUpload()` unconditionally. It already returns early
  without a file, so no `hasFile()` guard (that guard pushed the classes over mago's complexity limit).
- `FileType` still exceeds mago's cyclomatic-complexity limit by one because of its `buildView()`. It got the same
  `@mago-expect lint:cyclomatic-complexity` pragma `AbstractFile` uses.
- Test fixtures live in `tests/Unit/Form/Type/Fixtures/` under the autoloadable
  `SumoCoders\FrameworkCoreBundle\Tests\...` namespace, because phpcs forbids several classes per file.
- Projects with an app-level workaround (learntshapedacademycom `FileUploadChangeDetectionExtension`) can remove it
  after upgrading.
