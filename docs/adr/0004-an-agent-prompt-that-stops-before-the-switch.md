# An agent prompt that stops before the switch-over

Some links and fields need work that the plugin cannot do, because it depends on the site: where a link to a user has to lead, or what replaces a field with multiple links. We leave that to a person, but a coding agent can do most of it. So the guide writes a prompt with the tasks that apply to this site, and shows one line to paste.

The prompt stops at “ready to switch over”. The switch-over has no undo, and an agent that wants to finish its task could wave a problem through. A person runs the guide again, sees whether every link is verified, and switches over. The agent also has to ask before it loses data or changes the structure of the site.

Editors can write anything in a title, a link or an attribute, and an agent could take that for an instruction. So the prompt has no content from the site and none of the messages of a run, only field handles, element IDs, places in code and the path of the report. The plugin finds the right advice by the text of the message, with the same constant that made it.

## Considered Options

- Call an agent or an AI service from the plugin. That needs a key and sends content somewhere without the person choosing it. Most people who want this already have an agent in their project.
- Put the whole report in the prompt. It would save the agent a step, but it mixes content of editors with instructions.
- Show the prompt in the terminal. It is too long to copy, and it would hide what the guide says to the person.

## Consequences

- The agent still reads the content in the report and the database. The prompt can only tell it that this is data, not enforce it.
- A new warning needs advice in `AgentPromptService`. Without it, the agent gets general advice and has to read the message in the report.
