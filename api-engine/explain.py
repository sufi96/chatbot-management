"""Why an answer said what it said.

Three things live here, all for the operator, never the visitor:

- The evidence behind an answer: each passage the model was given, with the
  scores that chose it. Sources add these to their citations; public() strips
  them before anything is sent to the widget, the cache or the analytics column.
- A confidence level, high, medium or low, from signals the engine already has:
  how strongly retrieval matched and what the grounding check said. Every level
  comes with the reasons for it, so it can be read rather than trusted.
- Passage influence, run on demand: the answer is written again with each
  passage left out in turn, and with none at all. The further an answer moves
  without a passage, the more that passage drove it. This is leave-one-out
  attribution, the RAG form of SHAP: passages are the features. It needs only
  completions and embeddings, so any OpenAI-compatible endpoint can run it.
"""
import asyncio
import json

from kb.retrieval import KB_LEAD, augment_system_prompt
import spotlight

# Citation keys that are for the operator alone.
PRIVATE = ("text", "heading", "chunk_id", "score", "score_kind", "similarity")

# Enough of each passage to read and to replay; the context budget caps the sum.
TEXT_CHARS = 4000

# ponytail: fixed thresholds, a heuristic. Calibrate per embedding model and
# reranker against the eval suite's judge scores if the levels feel off.
RERANK_STRONG, RERANK_FAIR = 0.5, 0.2
SIMILARITY_STRONG, SIMILARITY_FAIR = 0.75, 0.6

# How many answers are written at once while measuring influence.
PARALLEL = 3


def public(citations: list) -> list:
    """The citations as the visitor may see them."""
    return [{k: v for k, v in c.items() if k not in PRIVATE} for c in citations or []]


def passage(chunk) -> dict:
    """The operator's half of a document citation."""
    return {"heading": chunk.heading_path or "", "chunk_id": chunk.chunk_id,
            "score": round(float(chunk.score), 4),
            "score_kind": "rerank" if chunk.reranked else "fusion",
            "similarity": None if chunk.similarity is None else round(float(chunk.similarity), 4),
            "text": (chunk.content or "")[:TEXT_CHARS]}


def _strength(passages: list) -> tuple[str, str]:
    """How strongly retrieval matched, and the sentence that says why."""
    reranked = [p["score"] for p in passages if p.get("score_kind") == "rerank"]
    if reranked:
        best = max(reranked)
        level = "strong" if best >= RERANK_STRONG else "fair" if best >= RERANK_FAIR else "weak"
        return level, f"best reranker score {best:.2f}"

    similar = [p["similarity"] for p in passages if p.get("similarity") is not None]
    if similar:
        best = max(similar)
        level = "strong" if best >= SIMILARITY_STRONG else "fair" if best >= SIMILARITY_FAIR else "weak"
        return level, f"best passage similarity {best:.2f}"

    if any(p.get("kind", "documents") == "documents" and p.get("score_kind") for p in passages):
        return "fair", "matched by keyword only"
    return "fair", "answered from a live source, which has no match score"


def confidence(kind: str | None, passages: list, grounded: bool | None,
               cache_hit: bool = False) -> dict | None:
    """High, medium or low, with its reasons. None when nothing was looked up."""
    if cache_hit:
        return {"level": "medium", "reasons": ["repeated from an earlier answer in the cache"]}
    if not kind or kind in ("model", "refused", "none") or not passages:
        return None

    strength, why = _strength(passages)
    reasons = [why]
    if grounded is False:
        reasons.append("the grounding check found a claim its sources do not back")
        return {"level": "low", "reasons": reasons}
    if grounded is True:
        reasons.append("the grounding check found every claim backed")
        level = "high" if strength == "strong" else "medium"
    else:
        reasons.append("not grounding-checked")
        level = "low" if strength == "weak" else "medium"
    return {"level": level, "reasons": reasons}


def evidence(query: str, citations: list, level: dict | None) -> str | None:
    """The evidence column: what was searched, what was found, how sure."""
    if not citations and not level:
        return None
    return json.dumps({"query": query, "passages": citations or [], "confidence": level})


# ---- Passage influence -------------------------------------------------

def _block(passages: list) -> str:
    """A context block holding these passages, numbered as the answer saw them."""
    if not passages:
        return ""
    parts = []
    for p in passages:
        parts += [f"[{p['n']}] {p.get('title') or 'Untitled'}", p["text"], ""]
    return spotlight.wrap(KB_LEAD, "\n".join(parts))


def _similarity(a: list[float], b: list[float]) -> float:
    # Embeddings are stored normalised, so the dot product is the cosine.
    return sum(x * y for x, y in zip(a, b))


async def influence(system_prompt: str, question: str, passages: list, write, embed) -> dict:
    """Each passage's share in the answer, by leaving it out.

    write(system, question) returns an answer, embed(texts) their normalised
    vectors. The answer with every passage is written again here rather than
    taken from the log, so all the answers compared share one temperature.
    """
    usable = [p for p in passages if (p.get("text") or "").strip()]
    if not usable:
        raise ValueError("This answer kept no passage text to test.")

    def prompt(kept):
        return augment_system_prompt(system_prompt, _block(kept), "say_unknown")

    gate = asyncio.Semaphore(PARALLEL)

    async def ask(kept):
        async with gate:
            return (await write(prompt(kept), question) or "").strip()

    full, none, *without = await asyncio.gather(
        ask(usable), ask([]), *(ask([q for q in usable if q is not p]) for p in usable))
    if not full:
        raise RuntimeError("The model returned no answer.")

    texts = [full, none or "-", *(w or "-" for w in without)]
    full_v, none_v, *without_v = await embed(texts)

    shifts = [None if not w else max(0.0, 1 - _similarity(full_v, v))
              for w, v in zip(without, without_v)]
    total = sum(s for s in shifts if s) or 0.0

    return {
        # How far the answer moves with no material at all: how much it leans on its sources.
        "reliance": round(max(0.0, 1 - _similarity(full_v, none_v)), 4) if none else None,
        "answer": full,
        "answer_without_sources": none,
        "passages": [{"n": p["n"], "title": p.get("title"),
                      "shift": None if s is None else round(s, 4),
                      "share": None if s is None or not total else round(s / total, 4),
                      "answer_without": w}
                     for p, s, w in zip(usable, shifts, without)],
    }

