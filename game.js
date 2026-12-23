document.addEventListener("DOMContentLoaded", () => {
  const storageKey = "sakumon.tournament.v1";
  const form = document.querySelector("#participantForm");
  const search = document.querySelector("#participantSearch");
  const addParticipantButton = document.querySelector("#addParticipantButton");
  const avatarInput = document.querySelector("#participantAvatar");
  const backgroundInput = document.querySelector("#participantBackground");
  const avatarPreview = document.querySelector("#avatarPreview");
  const backgroundPreview = document.querySelector("#backgroundPreview");
  const suggestions = document.querySelector("#participantSuggestions");
  const roster = document.querySelector("#participantRoster");
  const feedback = document.querySelector("#gameFeedback");
  const storageWarning = document.querySelector("#storageWarning");
  const participantCount = document.querySelector("#participantCount");
  const bracketSizeLabel = document.querySelector("#bracketSizeLabel");
  const startButton = document.querySelector("#startTournamentButton");
  const editButton = document.querySelector("#editParticipantsButton");
  const clearButton = document.querySelector("#clearTournamentButton");
  const focusViewButton = document.querySelector("#focusViewButton");
  const overviewViewButton = document.querySelector("#overviewViewButton");
  const bracketInstructions = document.querySelector("#bracketInstructions");
  const duelStage = document.querySelector("#duelStage");
  const bracketViewport = document.querySelector("#bracketViewport");
  const emptyState = document.querySelector("#bracketEmptyState");
  const bracket = document.querySelector("#tournamentBracket");
  const defaultState = () => ({ participants: [], rounds: null, view: "focus" });
  const mediaDatabaseName = "sakumonTournamentMedia";
  const mediaStoreName = "characterCards";
  let state = defaultState();
  let storageAvailable = true;
  let mediaStorageAvailable = Boolean(window.indexedDB);
  let mediaDatabasePromise = null;
  let addingParticipant = false;
  let avatarPreviewUrl = null;
  let backgroundPreviewUrl = null;
  const characterMedia = new Map();
  const storageWarnings = { local: "", media: "" };

  const setFeedback = (message, type) => {
    feedback.textContent = message;
    feedback.className = `game-feedback${type ? ` is-${type}` : ""}`;
  };

  const renderStorageWarnings = () => {
    const messages = Object.values(storageWarnings).filter(Boolean);
    storageWarning.textContent = messages.join(" ");
    storageWarning.hidden = messages.length === 0;
  };

  const showStorageWarning = (message, category) => {
    storageWarnings[category] = message;
    renderStorageWarnings();
  };

  const clearStorageWarning = (category) => {
    storageWarnings[category] = "";
    renderStorageWarnings();
  };

  const isValidState = (value) => {
    if (!value || !Array.isArray(value.participants) || value.participants.length > 64
      || (value.view !== "focus" && value.view !== "overview")
      || !(value.rounds === null || Array.isArray(value.rounds))) {
      return false;
    }

    const ids = new Set();
    const names = new Set();
    for (const participant of value.participants) {
      if (!participant || typeof participant.id !== "string" || typeof participant.name !== "string"
        || participant.name.trim() === "" || participant.name.length > 50
        || ids.has(participant.id) || names.has(participant.name.trim().toLocaleLowerCase("id"))) {
        return false;
      }
      ids.add(participant.id);
      names.add(participant.name.trim().toLocaleLowerCase("id"));
    }

    if (value.rounds === null) return true;
    if (value.participants.length < 2 || value.rounds.length < 1 || value.rounds.length > 6) return false;

    let expectedMatches = value.rounds[0].length;
    if (!Number.isInteger(expectedMatches) || expectedMatches < 1 || expectedMatches > 32
      || (expectedMatches & (expectedMatches - 1)) !== 0) {
      return false;
    }
    for (const round of value.rounds) {
      if (!Array.isArray(round) || round.length !== expectedMatches
        || round.some((match) => !match || !(match.winnerId === null || ids.has(match.winnerId)))) {
        return false;
      }
      expectedMatches = Math.floor(expectedMatches / 2);
    }
    return expectedMatches === 0 && value.rounds[value.rounds.length - 1].length === 1;
  };

  try {
    const savedState = window.localStorage.getItem(storageKey);
    if (savedState !== null) {
      const parsedState = JSON.parse(savedState);
      if (!isValidState(parsedState)) {
        showStorageWarning("Data turnamen di browser tidak valid. Buat bagan baru untuk memulai lagi.", "local");
      } else {
        state = parsedState;
      }
    }
  } catch (error) {
    storageAvailable = false;
    showStorageWarning("Browser tidak dapat membaca penyimpanan turnamen. Perubahan mungkin tidak tersimpan.", "local");
    console.error("Unable to load tournament data:", error);
  }

  const persistState = () => {
    if (!storageAvailable) return;
    try {
      window.localStorage.setItem(storageKey, JSON.stringify(state));
      clearStorageWarning("local");
    } catch (error) {
      storageAvailable = false;
      showStorageWarning("Gagal menyimpan turnamen di browser. Periksa ruang penyimpanan atau izin browser.", "local");
      console.error("Unable to save tournament data:", error);
    }
  };

  const requestResult = (request) => new Promise((resolve, reject) => {
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error || new Error("Permintaan penyimpanan gambar gagal."));
  });

  const getMediaDatabase = () => {
    if (!mediaStorageAvailable) {
      return Promise.reject(new Error("Penyimpanan gambar karakter tidak tersedia di browser ini."));
    }
    if (!mediaDatabasePromise) {
      mediaDatabasePromise = new Promise((resolve, reject) => {
        const request = window.indexedDB.open(mediaDatabaseName, 1);
        request.onupgradeneeded = () => {
          const database = request.result;
          if (!database.objectStoreNames.contains(mediaStoreName)) {
            database.createObjectStore(mediaStoreName, { keyPath: "participantId" });
          }
        };
        request.onsuccess = () => {
          const database = request.result;
          database.onversionchange = () => database.close();
          resolve(database);
        };
        request.onerror = () => reject(request.error || new Error("Database gambar karakter gagal dibuka."));
        request.onblocked = () => reject(new Error("Database gambar karakter sedang dipakai tab lain."));
      }).catch((error) => {
        mediaDatabasePromise = null;
        throw error;
      });
    }
    return mediaDatabasePromise;
  };

  const updateMediaStore = async (update) => {
    const database = await getMediaDatabase();
    return new Promise((resolve, reject) => {
      const transaction = database.transaction(mediaStoreName, "readwrite");
      update(transaction.objectStore(mediaStoreName));
      transaction.oncomplete = () => resolve();
      transaction.onerror = () => reject(transaction.error || new Error("Perubahan gambar karakter gagal."));
      transaction.onabort = () => reject(transaction.error || new Error("Penyimpanan gambar karakter dibatalkan."));
    });
  };

  const storeCharacterMedia = async (participantId, media) => {
    await updateMediaStore((store) => {
      store.put({
        participantId,
        avatar: media.avatar,
        background: media.background
      });
    });
    characterMedia.set(participantId, media);
    clearStorageWarning("media");
  };

  const deleteCharacterMedia = async (participantId) => {
    await updateMediaStore((store) => store.delete(participantId));
    characterMedia.delete(participantId);
    clearStorageWarning("media");
  };

  const clearCharacterMedia = async () => {
    await updateMediaStore((store) => store.clear());
    characterMedia.clear();
    clearStorageWarning("media");
  };

  const loadCharacterMedia = async () => {
    if (!mediaStorageAvailable) return;
    try {
      const database = await getMediaDatabase();
      const request = database.transaction(mediaStoreName, "readonly")
        .objectStore(mediaStoreName)
        .getAll();
      const storedCards = await requestResult(request);
      storedCards.forEach((card) => {
        if (card && typeof card.participantId === "string") {
          characterMedia.set(card.participantId, {
            avatar: typeof card.avatar === "string" ? card.avatar : null,
            background: typeof card.background === "string" ? card.background : null
          });
        }
      });
      clearStorageWarning("media");
    } catch (error) {
      mediaStorageAvailable = false;
      showStorageWarning("Gambar kartu karakter tidak dapat dimuat. Nama peserta tetap tersedia.", "media");
      console.error("Unable to load character card images:", error);
    }
    render();
  };

  const imageFileToDataUrl = async (file, label, maxDimension) => {
    if (!file) return null;
    const allowedTypes = ["image/jpeg", "image/png", "image/webp", "image/gif"];
    if (!allowedTypes.includes(file.type)) {
      throw new Error(`${label}: pilih file JPG, PNG, WebP, atau GIF.`);
    }
    if (file.size > 8 * 1024 * 1024) {
      throw new Error(`${label}: ukuran file maksimal 8 MB.`);
    }

    const objectUrl = window.URL.createObjectURL(file);
    try {
      const image = new Image();
      image.src = objectUrl;
      await image.decode();
      const scale = Math.min(1, maxDimension / Math.max(image.naturalWidth, image.naturalHeight));
      const canvas = document.createElement("canvas");
      canvas.width = Math.max(1, Math.round(image.naturalWidth * scale));
      canvas.height = Math.max(1, Math.round(image.naturalHeight * scale));
      const context = canvas.getContext("2d");
      if (!context) throw new Error("Browser tidak dapat memproses gambar.");
      context.drawImage(image, 0, 0, canvas.width, canvas.height);
      const webpImage = canvas.toDataURL("image/webp", 0.8);
      return webpImage.startsWith("data:image/webp")
        ? webpImage
        : canvas.toDataURL("image/jpeg", 0.82);
    } catch (error) {
      if (error instanceof Error && error.message === "Browser tidak dapat memproses gambar.") {
        throw error;
      }
      throw new Error(`${label}: gambar tidak bisa dibaca. Coba pilih file gambar lain.`);
    } finally {
      window.URL.revokeObjectURL(objectUrl);
    }
  };

  const updateImagePreview = (input, preview, oldUrl) => {
    const image = preview.querySelector("img");
    const placeholder = preview.querySelector("span");
    if (oldUrl) window.URL.revokeObjectURL(oldUrl);
    const file = input.files[0];
    if (!file) {
      image.removeAttribute("src");
      image.hidden = true;
      placeholder.hidden = false;
      preview.classList.remove("has-image");
      return null;
    }

    const url = window.URL.createObjectURL(file);
    image.src = url;
    image.hidden = false;
    placeholder.hidden = true;
    preview.classList.add("has-image");
    return url;
  };

  const participantById = (id) => state.participants.find((participant) => participant.id === id) || null;
  const nextPowerOfTwo = (number) => {
    let slots = 1;
    while (slots < number) slots *= 2;
    return slots;
  };
  const getMatchPlayers = (roundIndex, matchIndex) => {
    if (!state.rounds || !state.rounds[roundIndex]) return [null, null];
    if (roundIndex === 0) {
      return [
        state.participants[matchIndex * 2] ? state.participants[matchIndex * 2].id : null,
        state.participants[matchIndex * 2 + 1] ? state.participants[matchIndex * 2 + 1].id : null
      ];
    }
    const previousRound = state.rounds[roundIndex - 1];
    const firstMatch = previousRound[matchIndex * 2];
    const secondMatch = previousRound[matchIndex * 2 + 1];
    return [firstMatch ? firstMatch.winnerId : null, secondMatch ? secondMatch.winnerId : null];
  };

  const resolveByes = () => {
    if (!state.rounds) return;
    state.rounds.forEach((round, roundIndex) => {
      round.forEach((match, matchIndex) => {
        const [firstPlayerId, secondPlayerId] = getMatchPlayers(roundIndex, matchIndex);
        if (match.winnerId !== firstPlayerId && match.winnerId !== secondPlayerId) {
          match.winnerId = null;
        }
        if (firstPlayerId && !secondPlayerId) match.winnerId = firstPlayerId;
        else if (!firstPlayerId && secondPlayerId) match.winnerId = secondPlayerId;
        else if (!firstPlayerId && !secondPlayerId) match.winnerId = null;
      });
    });
  };

  const getActiveMatch = () => {
    if (!state.rounds) return null;
    for (let roundIndex = 0; roundIndex < state.rounds.length; roundIndex += 1) {
      for (let matchIndex = 0; matchIndex < state.rounds[roundIndex].length; matchIndex += 1) {
        const [firstPlayerId, secondPlayerId] = getMatchPlayers(roundIndex, matchIndex);
        if (firstPlayerId && secondPlayerId && !state.rounds[roundIndex][matchIndex].winnerId) {
          return { roundIndex, matchIndex, firstPlayerId, secondPlayerId };
        }
      }
    }
    return null;
  };

  const getChampion = () => {
    if (!state.rounds) return null;
    const finalRound = state.rounds[state.rounds.length - 1];
    return finalRound && finalRound.length === 1
      ? participantById(finalRound[0].winnerId)
      : null;
  };

  const roundName = (roundIndex) => {
    const roundsRemaining = state.rounds.length - roundIndex;
    if (roundsRemaining === 1) return "Final";
    if (roundsRemaining === 2) return "Semifinal";
    if (roundsRemaining === 3) return "Perempat final";
    return `Babak ${roundIndex + 1}`;
  };

  const createPlayerButton = (participant, options) => {
    const button = document.createElement("button");
    button.type = "button";
    button.className = options.className;
    button.disabled = options.disabled;
    button.setAttribute("aria-label", options.ariaLabel);
    button.setAttribute("aria-pressed", String(options.selected));
    if (options.winner) button.classList.add("is-winner");
    if (options.onClick) button.addEventListener("click", options.onClick);

    const media = participant ? characterMedia.get(participant.id) : null;
    if (media && media.background) {
      button.classList.add("has-character-background");
      const background = document.createElement("img");
      background.className = "character-card-background";
      background.src = media.background;
      background.alt = "";
      background.draggable = false;
      const shade = document.createElement("span");
      shade.className = "character-card-shade";
      shade.setAttribute("aria-hidden", "true");
      button.append(background, shade);
    }

    const surface = document.createElement("span");
    surface.className = "fighter-surface";
    if (media && media.avatar) {
      const avatar = document.createElement("img");
      avatar.className = "fighter-avatar";
      avatar.src = media.avatar;
      avatar.alt = "";
      avatar.draggable = false;
      surface.append(avatar);
    } else {
      const emblem = document.createElement("span");
      emblem.className = "fighter-emblem";
      emblem.setAttribute("aria-hidden", "true");
      emblem.textContent = participant ? participant.name.trim().charAt(0).toLocaleUpperCase("id") : "·";
      surface.append(emblem);
    }
    const name = document.createElement("span");
    name.className = "fighter-name";
    name.textContent = participant ? participant.name : options.placeholder;
    surface.append(name);
    if (options.winner) {
      const winnerMark = document.createElement("span");
      winnerMark.className = "fighter-winner-mark";
      winnerMark.setAttribute("aria-label", "Pemenang terpilih");
      winnerMark.textContent = "✓";
      surface.append(winnerMark);
    }
    button.append(surface);
    return button;
  };

  const chooseWinner = (roundIndex, matchIndex, winnerId) => {
    const match = state.rounds[roundIndex][matchIndex];
    if (match.winnerId === winnerId) return;
    match.winnerId = winnerId;

    let affectedMatchIndex = matchIndex;
    for (let nextRoundIndex = roundIndex + 1; nextRoundIndex < state.rounds.length; nextRoundIndex += 1) {
      affectedMatchIndex = Math.floor(affectedMatchIndex / 2);
      state.rounds[nextRoundIndex][affectedMatchIndex].winnerId = null;
    }
    resolveByes();
    persistState();
    const winner = participantById(winnerId);
    setFeedback(`${winner ? winner.name : "Peserta"} menang! Bagan diperbarui.`, "success");
    render();
  };

  const renderSuggestions = () => {
    suggestions.replaceChildren();
    const name = search.value.trim();
    if (!name || state.rounds) return;

    const normalizedName = name.toLocaleLowerCase("id");
    const exactMatch = state.participants.find((participant) => (
      participant.name.trim().toLocaleLowerCase("id") === normalizedName
    ));
    if (exactMatch) {
      const note = document.createElement("div");
      note.className = "participant-suggestion participant-suggestion-note";
      note.textContent = `${exactMatch.name} sudah ada di daftar peserta.`;
      suggestions.append(note);
      return;
    }

    const button = document.createElement("button");
    button.type = "button";
    button.className = "participant-suggestion participant-suggestion-add";
    const plus = document.createElement("span");
    plus.className = "suggestion-plus";
    plus.setAttribute("aria-hidden", "true");
    plus.textContent = "+";
    const description = document.createElement("span");
    description.className = "suggestion-copy";
    const title = document.createElement("strong");
    title.textContent = name;
    const caption = document.createElement("small");
    caption.textContent = avatarInput.files.length || backgroundInput.files.length
      ? "Buat kartu dengan gambar yang dipilih"
      : "Tambahkan nama ini sebagai peserta";
    description.append(title, caption);
    button.append(plus, description);
    button.disabled = addingParticipant || state.participants.length >= 64;
    button.addEventListener("click", () => addParticipant(name));
    suggestions.append(button);
  };

  const addParticipant = async (rawName) => {
    const name = rawName.trim();
    if (!name) {
      setFeedback("Ketik nama peserta terlebih dahulu.", "error");
      return false;
    }
    if (state.rounds) {
      setFeedback("Bagan sudah berjalan. Klik “Ubah daftar peserta” sebelum menambah nama.", "error");
      return false;
    }
    if (state.participants.length >= 64) {
      setFeedback("Maksimal 64 peserta untuk satu turnamen.", "error");
      return false;
    }
    const normalizedName = name.toLocaleLowerCase("id");
    if (state.participants.some((participant) => (
      participant.name.trim().toLocaleLowerCase("id") === normalizedName
    ))) {
      setFeedback("Nama tersebut sudah ada di daftar peserta.", "error");
      return false;
    }
    if (addingParticipant) return false;

    const id = window.crypto && typeof window.crypto.randomUUID === "function"
      ? window.crypto.randomUUID()
      : `participant-${Date.now()}-${Math.random().toString(36).slice(2)}`;
    addingParticipant = true;
    renderRoster();
    let added = false;

    try {
      const [avatar, background] = await Promise.all([
        imageFileToDataUrl(avatarInput.files[0], "Foto profil", 360),
        imageFileToDataUrl(backgroundInput.files[0], "Background kartu", 960)
      ]);
      const media = { avatar, background };
      if (avatar || background) {
        try {
          await storeCharacterMedia(id, media);
        } catch (error) {
          showStorageWarning("Gambar kartu gagal disimpan. Coba lagi atau lanjutkan tanpa gambar.", "media");
          console.error("Unable to save character card images:", error);
          throw new Error("Penyimpanan gambar karakter gagal. Periksa ruang dan izin penyimpanan browser.");
        }
      }

      state.participants.push({ id, name });
      search.value = "";
      avatarInput.value = "";
      backgroundInput.value = "";
      avatarPreviewUrl = updateImagePreview(avatarInput, avatarPreview, avatarPreviewUrl);
      backgroundPreviewUrl = updateImagePreview(backgroundInput, backgroundPreview, backgroundPreviewUrl);
      persistState();
      setFeedback(`Kartu karakter ${name} ditambahkan ke daftar peserta.`, "success");
      added = true;
    } catch (error) {
      setFeedback(error instanceof Error ? error.message : "Kartu karakter gagal dibuat.", "error");
    } finally {
      addingParticipant = false;
    }

    render();
    if (added) search.focus();
    return added;
  };

  const renderRoster = () => {
    roster.replaceChildren();
    participantCount.textContent = `${state.participants.length} peserta`;
    const canEdit = !state.rounds && !addingParticipant;
    search.disabled = !canEdit;
    addParticipantButton.disabled = !canEdit;
    avatarInput.disabled = !canEdit;
    backgroundInput.disabled = !canEdit;
    startButton.disabled = addingParticipant || state.participants.length < 2;
    startButton.textContent = state.rounds ? "Buat ulang bagan" : "Buat bagan turnamen";
    editButton.hidden = !state.rounds;
    clearButton.hidden = state.participants.length === 0;
    clearButton.disabled = addingParticipant;

    if (state.participants.length >= 2) {
      const slots = nextPowerOfTwo(state.participants.length);
      const byes = slots - state.participants.length;
      bracketSizeLabel.textContent = `${slots} slot${byes ? ` · ${byes} bye otomatis` : ""}`;
    } else {
      bracketSizeLabel.textContent = "Bagan akan dibuat otomatis";
    }

    if (state.participants.length === 0) {
      const empty = document.createElement("p");
      empty.className = "participant-roster-empty";
      empty.textContent = "Belum ada peserta. Tambahkan nama untuk mulai.";
      roster.append(empty);
      return;
    }

    state.participants.forEach((participant, index) => {
      const card = document.createElement("div");
      card.className = "participant-roster-card";
      const media = characterMedia.get(participant.id);
      if (media && media.background) {
        card.classList.add("has-character-background");
        const background = document.createElement("img");
        background.className = "character-card-background";
        background.src = media.background;
        background.alt = "";
        background.draggable = false;
        const shade = document.createElement("span");
        shade.className = "character-card-shade";
        shade.setAttribute("aria-hidden", "true");
        card.append(background, shade);
      }

      const content = document.createElement("div");
      content.className = "participant-roster-content";
      if (media && media.avatar) {
        const avatar = document.createElement("img");
        avatar.className = "participant-roster-avatar";
        avatar.src = media.avatar;
        avatar.alt = "";
        avatar.draggable = false;
        content.append(avatar);
      } else {
        const number = document.createElement("span");
        number.className = "participant-roster-number";
        number.textContent = String(index + 1).padStart(2, "0");
        content.append(number);
      }
      const name = document.createElement("strong");
      name.className = "participant-roster-name";
      name.textContent = participant.name;
      content.append(name);
      card.append(content);

      if (canEdit) {
        const removeButton = document.createElement("button");
        removeButton.type = "button";
        removeButton.className = "participant-remove";
        removeButton.setAttribute("aria-label", `Hapus peserta ${participant.name}`);
        removeButton.textContent = "×";
        removeButton.addEventListener("click", async () => {
          state.participants = state.participants.filter((entry) => entry.id !== participant.id);
          persistState();
          setFeedback(`${participant.name} dihapus dari daftar.`, "");
          render();
          if (media) {
            try {
              await deleteCharacterMedia(participant.id);
            } catch (error) {
              showStorageWarning("Gambar peserta yang dihapus gagal dibersihkan dari penyimpanan browser.", "media");
              console.error("Unable to delete character card images:", error);
            }
          }
        });
        card.append(removeButton);
      }
      roster.append(card);
    });
  };

  const renderDuelStage = () => {
    duelStage.replaceChildren();
    duelStage.classList.remove("duel-stage-idle", "duel-stage-champion");
    if (!state.rounds) {
      duelStage.classList.add("duel-stage-idle");
      const title = document.createElement("strong");
      title.textContent = "Siapkan para peserta";
      const caption = document.createElement("span");
      caption.textContent = "Setelah bagan dibuat, duel pertama akan tampil besar di sini.";
      duelStage.append(title, caption);
      return;
    }

    duelStage.classList.remove("duel-stage-idle");
    const champion = getChampion();
    if (champion) {
      duelStage.classList.add("duel-stage-champion");
      const trophy = document.createElement("span");
      trophy.className = "duel-champion-trophy";
      trophy.setAttribute("aria-hidden", "true");
      trophy.textContent = "🏆";
      const title = document.createElement("strong");
      title.textContent = `${champion.name} juara turnamen!`;
      const caption = document.createElement("span");
      caption.textContent = "Semua pertandingan telah selesai.";
      duelStage.append(trophy, title, caption);
      return;
    }

    const activeMatch = getActiveMatch();
    if (!activeMatch) {
      const title = document.createElement("strong");
      title.textContent = "Menunggu hasil pertandingan";
      const caption = document.createElement("span");
      caption.textContent = "Selesaikan pertandingan sebelumnya untuk membuka duel berikutnya.";
      duelStage.append(title, caption);
      return;
    }

    const heading = document.createElement("div");
    heading.className = "duel-stage-heading";
    const title = document.createElement("strong");
    title.textContent = roundName(activeMatch.roundIndex);
    const caption = document.createElement("span");
    caption.textContent = `Pertandingan ${activeMatch.matchIndex + 1} · klik kartu pemenang`;
    heading.append(title, caption);

    const showdown = document.createElement("div");
    showdown.className = "duel-showdown";
    [activeMatch.firstPlayerId, activeMatch.secondPlayerId].forEach((playerId, index) => {
      const participant = participantById(playerId);
      const card = createPlayerButton(participant, {
        className: `duel-fighter duel-fighter-${index === 0 ? "left" : "right"}`,
        disabled: false,
        selected: false,
        winner: false,
        placeholder: "Peserta",
        ariaLabel: `Pilih ${participant ? participant.name : "peserta"} sebagai pemenang`,
        onClick: () => chooseWinner(activeMatch.roundIndex, activeMatch.matchIndex, playerId)
      });
      showdown.append(card);
      if (index === 0) {
        const clash = document.createElement("div");
        clash.className = "sword-clash";
        clash.setAttribute("aria-label", "Dua pedang beradu");
        clash.innerHTML = '<span aria-hidden="true">⚔</span><span aria-hidden="true">⚔</span>';
        showdown.append(clash);
      }
    });
    duelStage.append(heading, showdown);
  };

  const createMatchNode = (roundIndex, matchIndex) => {
    const [firstPlayerId, secondPlayerId] = getMatchPlayers(roundIndex, matchIndex);
    const match = state.rounds[roundIndex][matchIndex];
    const firstPlayer = participantById(firstPlayerId);
    const secondPlayer = participantById(secondPlayerId);
    const node = document.createElement("article");
    node.className = "bracket-match";
    node.dataset.round = String(roundIndex);
    node.dataset.match = String(matchIndex);

    const meta = document.createElement("div");
    meta.className = "bracket-match-meta";
    meta.textContent = `Match ${String(matchIndex + 1).padStart(2, "0")}`;
    const fighters = document.createElement("div");
    fighters.className = "bracket-match-fighters";

    const hasDuel = Boolean(firstPlayerId && secondPlayerId);
    const matchFinished = Boolean(match.winnerId);
    const playerButtons = [
      { player: firstPlayer, id: firstPlayerId },
      { player: secondPlayer, id: secondPlayerId }
    ];
    playerButtons.forEach((entry, playerIndex) => {
      const winner = entry.id !== null && entry.id === match.winnerId;
      const button = createPlayerButton(entry.player, {
        className: "match-player",
        disabled: !hasDuel,
        selected: winner,
        winner,
        placeholder: (firstPlayerId || secondPlayerId) ? "BYE" : "Menunggu peserta",
        ariaLabel: entry.player
          ? `Pilih ${entry.player.name} sebagai pemenang ${roundName(roundIndex)}`
          : (firstPlayerId || secondPlayerId) ? "Slot bye otomatis" : "Slot menunggu peserta",
        onClick: entry.id
          ? () => chooseWinner(roundIndex, matchIndex, entry.id)
          : null
      });
      if (!entry.player && (firstPlayerId || secondPlayerId)) {
        button.classList.add("is-bye");
      }
      fighters.append(button);
      if (playerIndex === 0) {
        const divider = document.createElement("span");
        divider.className = "bracket-versus";
        divider.textContent = hasDuel ? "VS" : (firstPlayerId || secondPlayerId) ? "BYE" : "·";
        fighters.append(divider);
      }
    });

    const status = document.createElement("div");
    status.className = "bracket-match-status";
    if (matchFinished && match.winnerId) {
      const winner = participantById(match.winnerId);
      status.textContent = winner ? `Pemenang: ${winner.name}` : "Pemenang dipilih";
    } else if (firstPlayerId || secondPlayerId) {
      status.textContent = "Maju otomatis";
    } else {
      status.textContent = "Menunggu hasil babak sebelumnya";
    }
    node.append(meta, fighters, status);
    return node;
  };

  const drawConnectors = () => {
    if (!state.rounds || bracket.hidden) return;
    const svgNamespace = "http://www.w3.org/2000/svg";
    const boardRect = bracket.getBoundingClientRect();
    const width = Math.max(bracket.scrollWidth, bracket.clientWidth);
    const height = Math.max(bracket.scrollHeight, bracket.clientHeight);
    const svg = bracket.querySelector(".bracket-connectors");
    if (!svg || width === 0 || height === 0) return;
    svg.setAttribute("width", String(width));
    svg.setAttribute("height", String(height));
    svg.setAttribute("viewBox", `0 0 ${width} ${height}`);
    svg.replaceChildren();

    for (let roundIndex = 1; roundIndex < state.rounds.length; roundIndex += 1) {
      for (let matchIndex = 0; matchIndex < state.rounds[roundIndex].length; matchIndex += 1) {
        const parent = bracket.querySelector(
          `.bracket-match[data-round="${roundIndex}"][data-match="${matchIndex}"]`
        );
        if (!parent) continue;
        const parentRect = parent.getBoundingClientRect();
        const firstChild = bracket.querySelector(
          `.bracket-match[data-round="${roundIndex - 1}"][data-match="${matchIndex * 2}"]`
        );
        const secondChild = bracket.querySelector(
          `.bracket-match[data-round="${roundIndex - 1}"][data-match="${matchIndex * 2 + 1}"]`
        );
        if (!firstChild || !secondChild) continue;

        const firstRect = firstChild.getBoundingClientRect();
        const secondRect = secondChild.getBoundingClientRect();
        const startX = firstRect.right - boardRect.left;
        const secondStartX = secondRect.right - boardRect.left;
        const endX = parentRect.left - boardRect.left;
        const firstY = firstRect.top + firstRect.height / 2 - boardRect.top;
        const secondY = secondRect.top + secondRect.height / 2 - boardRect.top;
        const parentY = parentRect.top + parentRect.height / 2 - boardRect.top;
        const middleX = (startX + endX) / 2;
        const [firstPlayerId, secondPlayerId] = getMatchPlayers(roundIndex, matchIndex);
        const parentIds = [firstPlayerId, secondPlayerId];

        [
          { element: firstChild, x: startX, y: firstY },
          { element: secondChild, x: secondStartX, y: secondY }
        ].forEach((entry) => {
          const childMatch = state.rounds[roundIndex - 1][Number(entry.element.dataset.match)];
          const path = document.createElementNS(svgNamespace, "path");
          path.setAttribute("d", `M ${entry.x} ${entry.y} H ${middleX} V ${parentY} H ${endX}`);
          const isAdvanced = childMatch.winnerId && parentIds.includes(childMatch.winnerId);
          path.setAttribute("class", `bracket-connector${isAdvanced ? " is-advanced" : ""}`);
          svg.append(path);
        });
      }
    }
  };

  const renderBracket = () => {
    const hasBracket = Boolean(state.rounds);
    emptyState.hidden = hasBracket;
    bracket.hidden = !hasBracket;
    bracket.replaceChildren();
    if (!hasBracket) {
      bracketInstructions.textContent = "Tambahkan minimal dua peserta untuk membuat bagan.";
      renderDuelStage();
      return;
    }

    bracket.classList.toggle("is-overview", state.view === "overview");
    const bracketStyles = window.getComputedStyle(bracket);
    const nodeHeight = Number.parseFloat(bracketStyles.getPropertyValue("--bracket-node-height")) || 118;
    const baseGap = Number.parseFloat(bracketStyles.getPropertyValue("--bracket-base-gap")) || 24;
    const matchPitch = nodeHeight + baseGap;
    const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    svg.classList.add("bracket-connectors");
    svg.setAttribute("aria-hidden", "true");
    bracket.append(svg);

    state.rounds.forEach((round, roundIndex) => {
      const column = document.createElement("section");
      column.className = "bracket-round";
      column.setAttribute("aria-label", roundName(roundIndex));
      const title = document.createElement("h3");
      title.className = "bracket-round-title";
      title.textContent = roundName(roundIndex);
      const matches = document.createElement("div");
      matches.className = "bracket-round-matches";
      const roundScale = 2 ** roundIndex;
      matches.style.setProperty("--round-offset", `${((roundScale - 1) * matchPitch) / 2}px`);
      matches.style.setProperty("--round-gap", `${roundScale * matchPitch - nodeHeight}px`);
      round.forEach((match, matchIndex) => matches.append(createMatchNode(roundIndex, matchIndex)));
      column.append(title, matches);
      bracket.append(column);
    });

    bracketInstructions.textContent = getChampion()
      ? "Turnamen selesai. Pemenang setiap pertandingan tersimpan di bagan."
      : "Klik kartu peserta di duel utama atau bagan untuk menentukan pemenang.";
    renderDuelStage();
    window.requestAnimationFrame(drawConnectors);
  };

  const renderView = () => {
    const isOverview = state.view === "overview";
    focusViewButton.classList.toggle("active", !isOverview);
    overviewViewButton.classList.toggle("active", isOverview);
    focusViewButton.setAttribute("aria-pressed", String(!isOverview));
    overviewViewButton.setAttribute("aria-pressed", String(isOverview));
    bracketViewport.classList.toggle("is-overview", isOverview);
    duelStage.classList.toggle("is-hidden-in-overview", isOverview);
    bracket.classList.toggle("is-overview", isOverview);
  };

  const render = () => {
    renderRoster();
    renderSuggestions();
    renderBracket();
    renderView();
  };

  form.addEventListener("submit", (event) => {
    event.preventDefault();
    addParticipant(search.value);
  });
  search.addEventListener("input", renderSuggestions);
  avatarInput.addEventListener("change", () => {
    avatarPreviewUrl = updateImagePreview(avatarInput, avatarPreview, avatarPreviewUrl);
    renderSuggestions();
  });
  backgroundInput.addEventListener("change", () => {
    backgroundPreviewUrl = updateImagePreview(backgroundInput, backgroundPreview, backgroundPreviewUrl);
    renderSuggestions();
  });

  startButton.addEventListener("click", () => {
    if (addingParticipant || state.participants.length < 2) return;
    if (state.rounds && !window.confirm("Buat ulang bagan? Hasil pertandingan yang sekarang akan dihapus.")) return;

    const slotCount = nextPowerOfTwo(state.participants.length);
    const roundCount = Math.log2(slotCount);
    state.rounds = Array.from({ length: roundCount }, (_, roundIndex) => (
      Array.from({ length: slotCount / (2 ** (roundIndex + 1)) }, () => ({ winnerId: null }))
    ));
    resolveByes();
    persistState();
    setFeedback(`Bagan ${slotCount} slot berhasil dibuat. Selamat bertanding!`, "success");
    render();
    document.querySelector("#bracketHeading").scrollIntoView({ behavior: "smooth", block: "start" });
  });

  editButton.addEventListener("click", () => {
    if (!window.confirm("Mengubah daftar peserta akan menghapus hasil pertandingan. Lanjutkan?")) return;
    state.rounds = null;
    persistState();
    setFeedback("Bagan dihapus. Sekarang kamu bisa mengubah daftar peserta.", "");
    render();
  });

  clearButton.addEventListener("click", async () => {
    if (addingParticipant) return;
    if (!window.confirm("Hapus semua peserta dan hasil turnamen dari browser ini?")) return;
    state = defaultState();
    persistState();
    setFeedback("Daftar peserta dan turnamen sudah dihapus.", "");
    render();
    try {
      await clearCharacterMedia();
    } catch (error) {
      showStorageWarning("Daftar peserta dihapus, tetapi sebagian gambar karakter gagal dibersihkan.", "media");
      console.error("Unable to clear character card images:", error);
    }
  });

  focusViewButton.addEventListener("click", () => {
    state.view = "focus";
    persistState();
    render();
  });
  overviewViewButton.addEventListener("click", () => {
    state.view = "overview";
    persistState();
    render();
  });
  window.addEventListener("resize", () => window.requestAnimationFrame(drawConnectors));

  render();
  loadCharacterMedia();
});
