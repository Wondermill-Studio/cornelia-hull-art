# Agent instructions

Read these first, in order:

1. [docs/project-brief.md](docs/project-brief.md): what the project is and
   how we work.
2. [docs/project-status.md](docs/project-status.md): where it stands and
   what to do next.
3. [docs/decisions.md](docs/decisions.md): what was decided and who
   approved it.
4. [docs/development.md](docs/development.md): how to run things.

The rules that most often get broken:

- Stay inside the project directory. Raise any host-level install or change
  with the owner before doing it.
- Run everything in the dev stack (`make up`, `make ci`, `make e2e`), not
  with host PHP or Node.
- One branch per phase; one pull request when the phase is ready and the
  owner asks for it. Never commit to `main`, merge, or start the next phase
  without his approval.
- The repository is public. Secrets live in Doppler only, and never in
  logs, screenshots or test artifacts.
- Token utilities only in components: no colour literals, no font names.
- Never crop artwork images. Never destroy a source photograph.
- Check interface work in the headless browser before handing it over.
- Say plainly what you verified and what you only believe.

Keep the three project documents current as you work; `CONTRIBUTING.md`
says which one to update when. Record a decision when it is made, with its
approval level, and never present an inference as the owner's decision.
