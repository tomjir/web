const quizForms = document.querySelectorAll(".knowledge-check");

quizForms.forEach((quizForm) => {
  const questionGroups = [...quizForm.querySelectorAll("fieldset")];
  const resultOutput = quizForm.querySelector("[data-quiz-result]");
  const evaluateButton = quizForm.querySelector("[data-quiz-submit]");

  if (!resultOutput || !evaluateButton) {
    return;
  }

  evaluateButton.addEventListener("click", () => {
    let score = 0;
    const unanswered = [];

    questionGroups.forEach((questionGroup, index) => {
      const selectedAnswer = questionGroup.querySelector('input[type="radio"]:checked');
      questionGroup.removeAttribute("data-result");

      if (!selectedAnswer) {
        unanswered.push(index + 1);
        return;
      }

      const isCorrect = selectedAnswer.dataset.correct === "true";
      questionGroup.dataset.result = isCorrect ? "correct" : "incorrect";
      if (isCorrect) {
        score += 1;
      }
    });

    if (unanswered.length > 0) {
      resultOutput.textContent = `Vyberte odpověď u všech otázek. Nezodpovězené: ${unanswered.join(", ")}.`;
      return;
    }

    resultOutput.textContent = `Výsledek: ${score} z ${questionGroups.length} správně.`;
  });
});
