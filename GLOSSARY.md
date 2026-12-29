# Link Migrator

Moves the link fields of a Craft site from a third-party plugin to Craft's own Link field, without losing content.

## Language

**Source field**:
A Hyper, Typed Link or Linkit field whose links have to move.
_Avoid_: Hyper field (when Typed Link or Linkit is meant too), old field

**Source plugin**:
The plugin that a source field belongs to: Hyper, Typed Link Field or Linkit.

**Native field**:
The Craft Link field that receives the links of one source field.
_Avoid_: Target field, new field, prepared field

**Mapping**:
The record, in one environment, of which native field belongs to which source field.

**Guide**:
The command that leads a person through all steps of a migration.
_Avoid_: Wizard (that was the Control Panel screen removed in 1.5.0)

**Agent prompt**:
The file with which a coding agent can do the manual work that the guide found. It stops before the switch-over.
_Avoid_: Prompt (for a question that the guide asks)

**Separate commands**:
The commands that each perform one step without questions, for scripts and CI.

**Copy**:
To put the converted link of each source value in the native field. The source value stays.

**Verified**:
Said of a link whose native value was read back and matches its source value.

**Problem**:
A source value that cannot be copied, or can only be copied in part. It keeps its field from being switched over.
_Avoid_: Warning, mismatch

**Dead link**:
A link to an element that was deleted, or that is not in the site it points to. It is copied and verified like any other link, and keeps its text.
_Avoid_: Problem, broken link

**Mismatch**:
A line of template or PHP code that uses something a native link does not have.
_Avoid_: Problem

**Switch over**:
To remove the source field from the field layouts, so that the native field is the only one left. The `finalize` command does this.
_Avoid_: Cutover, rollback point

**Kept handle**:
The handle of the source field, taken over by the native field in the same layout when it is switched over.

### Environments

**Authoring environment**:
The one environment where fields and layouts are changed, and whose project config is deployed to the others.
_Avoid_: Local, development

**Downstream environment**:
An environment that receives its fields through deployed project config and has content of its own.
_Avoid_: Production (when any such environment is meant)

**Ready**:
Said of an environment in which every link that has to move is copied and verified.
