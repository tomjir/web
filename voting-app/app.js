const pollContent = document.querySelector("#poll-content");
const createForm = document.querySelector("#create-form");
const message = document.querySelector("#message");

function showMessage(text, isError = false) {
  message.textContent = text;
  message.classList.toggle("error", isError);
}

async function request(path, data) {
  const response = await fetch(path, data === undefined ? {} : {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(data),
  });
  const result = await response.json();
  if (!response.ok) throw new Error(result.error || "Something went wrong.");
  return result;
}

function renderPoll(poll) {
  pollContent.replaceChildren();
  const title = document.createElement("h2");
  title.id = "poll-title";
  title.textContent = poll ? poll.question : "No question yet.";
  pollContent.append(title);
  if (!poll) {
    const empty = document.createElement("p");
    empty.className = "muted";
    empty.textContent = "Create a poll to get the voting started.";
    pollContent.append(empty);
    return;
  }

  const subtitle = document.createElement("p");
  subtitle.className = "muted";
  subtitle.textContent = "Choose one answer below. You can vote more than once.";
  const form = document.createElement("form");
  form.className = "vote-form";
  const fieldset = document.createElement("fieldset");
  const legend = document.createElement("legend");
  legend.className = "sr-only";
  legend.textContent = "Choose your answer";
  fieldset.append(legend);
  const total = poll.votes.length;
  poll.options.forEach((option, index) => {
    const count = poll.votes.filter(vote => vote === index).length;
    const label = document.createElement("label");
    label.className = "option";
    const radio = document.createElement("input");
    radio.type = "radio";
    radio.name = "choice";
    radio.value = String(index);
    radio.required = true;
    const text = document.createElement("span");
    text.className = "option-text";
    text.textContent = option;
    const countText = document.createElement("span");
    countText.className = "count";
    countText.textContent = `${count} ${count === 1 ? "vote" : "votes"}`;
    label.append(radio, text, countText);
    fieldset.append(label);
  });
  const submit = document.createElement("button");
  submit.type = "submit";
  submit.className = "button button-accent";
  submit.textContent = "Cast my vote →";
  const totalText = document.createElement("p");
  totalText.className = "total";
  totalText.textContent = `${total} ${total === 1 ? "vote" : "votes"} in total`;
  form.append(fieldset, submit, totalText);
  form.addEventListener("submit", async event => {
    event.preventDefault();
    const selected = form.querySelector('input[name="choice"]:checked');
    if (!selected) return;
    submit.disabled = true;
    try {
      const result = await request("/api/vote", { pollId: poll.id, choice: Number(selected.value) });
      renderPoll(result.poll);
      showMessage("Your vote has been recorded.");
    } catch (error) {
      showMessage(error.message, true);
      if (error.message.includes("poll has changed")) {
        try {
          renderPoll((await request("/api/poll")).poll);
        } catch (refreshError) {
          showMessage(refreshError.message, true);
        }
      }
    } finally {
      submit.disabled = false;
    }
  });
  pollContent.append(subtitle, form);
}

createForm.addEventListener("submit", async event => {
  event.preventDefault();
  const submit = createForm.querySelector('button[type="submit"]');
  const question = document.querySelector("#question").value.trim();
  const options = document.querySelector("#options").value.split(/\r?\n/).map(option => option.trim()).filter(Boolean);
  submit.disabled = true;
  try {
    const result = await request("/api/poll", { question, options });
    renderPoll(result.poll);
    createForm.reset();
    showMessage("Your poll is ready.");
  } catch (error) {
    showMessage(error.message, true);
  } finally {
    submit.disabled = false;
  }
});

request("/api/poll").then(result => renderPoll(result.poll)).catch(error => showMessage(error.message, true));
