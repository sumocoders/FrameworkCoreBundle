# Uploading files

The bundle provides `AbstractFile`, a value object that handles file storage, naming, and lifecycle hooks for Doctrine
entities. Used with `FileType` for forms and a custom DBAL type for database persistence.

## Prerequisites

- A writable `public/files/` directory in your project
- The entity must have `#[ORM\HasLifecycleCallbacks]`

## Step 1: Create the value object

Create a class that extends `AbstractFile` and implements `getUploadDir()`. The upload directory is relative to
`public/files/`.

```php
<?php

namespace App\ValueObject;

use SumoCoders\FrameworkCoreBundle\ValueObject\AbstractFile;

final class UserDocument extends AbstractFile
{
    protected function getUploadDir(): string
    {
        return 'user/documents';
    }
}
```

Files are stored in `public/files/user/documents/` and served from `/files/user/documents/<filename>`.

## Step 2: Create the DBAL type

```php
<?php

namespace App\DBALType;

use App\ValueObject\UserDocument;
use SumoCoders\FrameworkCoreBundle\DBALType\AbstractFileType;

final class UserDocumentType extends AbstractFileType
{
    protected function createFromString(string $fileName): UserDocument
    {
        return UserDocument::fromString($fileName);
    }

    public function getName(): string
    {
        return 'user_document';
    }
}
```

Register it in `config/packages/doctrine.yaml`:

```yaml
doctrine:
  dbal:
    types:
      user_document: App\DBALType\UserDocumentType
```

## Step 3: Add to entity

```php
<?php

namespace App\Entity;

use App\ValueObject\UserDocument;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
class User
{
    #[ORM\Column(type: 'user_document', nullable: true)]
    private ?UserDocument $document = null;

    public function getDocument(): ?UserDocument
    {
        return $this->document;
    }

    public function setDocument(?UserDocument $document): void
    {
        $this->document = $document;
    }

    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    public function prepareDocument(): void
    {
        $this->document?->prepareToUpload();
    }

    #[ORM\PostPersist]
    #[ORM\PostUpdate]
    public function uploadDocument(): void
    {
        $this->document?->upload();
    }

    #[ORM\PostRemove]
    public function removeDocument(): void
    {
        $this->document?->remove();
    }
}
```

## Step 4: Add to form

```php
<?php

use App\ValueObject\UserDocument;
use SumoCoders\FrameworkCoreBundle\Form\Type\FileType;
use Symfony\Component\Form\Attribute\FormField;

#[FormField(FileType::class, [
    'file_class'          => UserDocument::class,
    'label'               => 'forms.labels.document',
    'help'                => 'forms.help.document',
    'accept'              => 'application/pdf',
    'show_preview'        => true,
    'preview_label'       => 'forms.labels.viewCurrentFile',
    'show_remove_file'    => true,
    'remove_file_label'   => 'forms.labels.removeFile',
    'required_file_error' => 'forms.not_blank',
])]
public ?UserDocument $document = null;
```

See [forms.md](forms.md) for the full `FileType` options reference.

## Template

```twig
{% if user.document %}
    <a href="{{ user.document.webPath }}">Download document</a>
{% endif %}
```

`AbstractFile` implements `__toString()` returning the raw stored filename (used internally by the DBAL type), **not**
the web path — always call `getWebPath()` explicitly in templates. `getWebPath()` returns an empty string if no file
exists.

## `AbstractFile` API

| Method                  | Description                                      |
|-------------------------|--------------------------------------------------|
| `getFileName()`         | Raw stored filename                              |
| `getWebPath()`          | Public URL path, or empty string if file missing |
| `getAbsolutePath()`     | Absolute filesystem path                         |
| `hasFile()`             | Whether a new `UploadedFile` is pending          |
| `markForDeletion()`     | Schedules the file for removal on next flush     |
| `setNamePrefix(string)` | Prepends a slug to the generated filename        |

## Internals

The overall data flow, from database column to bytes on disk:

```
Doctrine column (VARCHAR 255, the filename only)
   ⇅ AbstractFileType::convertToPHPValue / convertToDatabaseValue
Value object (AbstractFile subclass) — filename + optional pending UploadedFile
   ⇅ entity lifecycle callbacks (PrePersist/PreUpdate, PostPersist/PostUpdate, PostRemove)
Filesystem (public/files/<uploadDir>/<generatedName>.<ext>)
```

- The DBAL type only converts between the database value and the value object (`convertToPHPValue()` /
  `convertToDatabaseValue()`); it never touches the filesystem.
- The value object holds either a previously stored filename or a pending `UploadedFile` — never both at once.
- `PrePersist`/`PreUpdate` → `prepareToUpload()`: assigns the generated filename (no bytes moved yet).
- `PostPersist`/`PostUpdate` → `upload()`: moves the pending file to
  `public/files/<uploadDir>/<generatedName>.<ext>`, deleting the old file first if one is being replaced.
- `PostRemove` → `remove()`: deletes the file from disk.

**Caveat**: `upload()` runs in `PostPersist`/`PostUpdate`, which fires **after** the database row has already been
committed by the flush. If the actual file move fails at that point, the DB row is left pointing at a file that was
never successfully written — there is no automatic rollback of the DB write.

`setFile(UploadedFile $file)` and `markForDeletion()` **mutate the value object in place**: they move the current
filename to `oldFileName` and clear `fileName`. `setFile()` also returns a clone, but the form's property accessor
ignores that return value.

Since Doctrine ORM 3.8, Doctrine detects a change by comparing the database value of the original and the current
value object, not their identity. `FileType` and `ImageType` keep that working in their model transformer:

- `transform()` hands the form a clone, so the form never mutates the instance Doctrine holds as the original. A
  form that mutated it would make old and new value both convert to an empty string. Doctrine would then skip the
  column while `PostUpdate` still deletes the current file.
- `reverseTransform()` calls `prepareToUpload()` on a new upload, so the value already carries its generated
  filename when Doctrine computes the change set. `PreUpdate` runs after that computation and generates the final
  name again, which the UPDATE and the file move both use.

Code that sets a file on an entity outside these form types needs the same two steps: clone the value object before
calling `setFile()` or `markForDeletion()`, and call `prepareToUpload()` before the flush.

The value object's constructor is `protected`. Subclasses can only be built through the `fromUploadedFile()` /
`fromString()` static factories — never `new SubclassName()` directly.

## Troubleshooting

- **File not uploaded after form submit**: verify the three lifecycle methods (`prepareToUpload`, `upload`, `remove`)
  are present on the entity with the correct `#[ORM\*]` attributes
- **`public/files/` directory missing**: create it and ensure it is web-accessible; check your web server configuration
- **Old file not deleted on replace**: the `upload()` method deletes the old file; this only works if
  `prepareToUpload()` was called first in `PreUpdate`
- **File lost after an update (Doctrine ORM 3.8+)**: the value object Doctrine holds
  as the original got mutated, or the new file had no name before the flush. Use `FileType`, or follow the two steps
  at the end of the Internals section
- **Form always shows file as required**: `FileType` uses `required` based on whether the value object has an existing
  file; pass `'required' => false` to disable the constraint
