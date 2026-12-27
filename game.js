document.addEventListener("DOMContentLoaded", () => {
  const storageKey = "sakumon.tournament.v1";
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || "";
  const form = document.querySelector("#characterForm");
  const nameInput = document.querySelector("#characterName");
  const categoryInput = document.querySelector("#characterCategory");
  const librarySearch = document.querySelector("#characterSearch");
  const categoryFilter = document.querySelector("#characterCategoryFilter");
  const saveCharacterButton = document.querySelector("#saveCharacterButton");
  const cancelCharacterEditButton = document.querySelector("#cancelCharacterEditButton");
  const avatarInput = document.querySelector("#participantAvatar");
  const backgroundInput = document.querySelector("#participantBackground");
  const avatarPreview = document.querySelector("#avatarPreview");
  const backgroundPreview = document.querySelector("#backgroundPreview");
  const characterLibrary = document.querySelector("#characterLibrary");
  const characterLibraryEmpty = document.querySelector("#characterLibraryEmpty");
  const roster = document.querySelector("#participantRoster");
  const feedback = document.querySelector("#gameFeedback");
  const storageWarning = document.querySelector("#storageWarning");
  const characterCount = document.querySelector("#characterCount");
  const participantCount = document.querySelector("#participantCount");
  const bracketSizeLabel = document.querySelector("#bracketSizeLabel");
  const startButton = document.querySelector("#startTournamentButton");
  const editButton = document.querySelector("#editParticipantsButton");
  const clearButton = document.querySelector("#clearTournamentButton");
  const focusViewButton = document.querySelector("#focusViewButton");
  const overviewViewButton = document.querySelector("#overviewViewButton");
  const previousMatchButton = document.querySelector("#previousMatchButton");
  const resetTournamentButton = document.querySelector("#resetTournamentButton");
  const bracketInstructions = document.querySelector("#bracketInstructions");
  const duelStage = document.querySelector("#duelStage");
  const bracketViewport = document.querySelector("#bracketViewport");
  const emptyState = document.querySelector("#bracketEmptyState");
  const bracket = document.querySelector("#tournamentBracket");
  const defaultState = () => ({
    characters: [],
    participants: [],
    rounds: null,
    view: "focus",
    championAwardedId: null
  });
  const mediaDatabaseName = "sakumonTournamentMedia";
  const mediaStoreName = "characterCards";
  const maxCharacters = 500;
  let state = defaultState();
  let storageAvailable = true;
  let mediaStorageAvailable = Boolean(window.indexedDB);
  let mediaDatabasePromise = null;
  let savingCharacter = false;
  const expandedCategories = new Set();
  let expandedCharacterId = null;
  let avatarPreviewUrl = null;
  let backgroundPreviewUrl = null;
  let editingCharacterId = null;
  const characterMedia = new Map();
  const storageWarnings = { local: "", media: "" };

  const setFeedback = (message, type) => {
    feedback.textContent = message;
    feedback.className = `game-feedback${type ? ` is-${type}` : ""}`;
  };

  const createTournamentWinBadge = (count, className) => {
    if (count < 1) return null;
    const badge = document.createElement("span");
    const label = `${count} kali juara turnamen`;
    badge.className = className;
    badge.textContent = `★ ${count}`;
    badge.title = label;
    badge.setAttribute("role", "img");
    badge.setAttribute("aria-label", label);
    return badge;
  };

  const createPremiumGlassDecoration = () => {
    const decoration = document.createElement("span");
    decoration.className = "premium-glass-decoration";
    decoration.setAttribute("aria-hidden", "true");
    return decoration;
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

  const normalizeState = (value) => {
    if (!value || !Array.isArray(value.participants)) return value;
    const storedCharacters = Array.isArray(value.characters)
      ? value.characters
      : value.participants.map((participant) => (
        participant && typeof participant === "object"
          ? { ...participant, category: "Lainnya" }
          : participant
      ));
    const characters = storedCharacters.map((character) => (
      character && typeof character === "object"
        ? {
          ...character,
          tournamentWins: Number.isSafeInteger(character.tournamentWins) && character.tournamentWins >= 0
            ? character.tournamentWins
            : 0
        }
        : character
    ));
    const charactersById = new Map(
      characters
        .filter((character) => character && typeof character.id === "string")
        .map((character) => [character.id, character])
    );
    const participants = value.participants.map((participant) => {
      if (!participant || typeof participant !== "object") return participant;
      return charactersById.get(participant.id) || participant;
    });
    let championAwardedId = value.championAwardedId === undefined ? null : value.championAwardedId;
    if (value.championAwardedId === undefined && Array.isArray(value.rounds) && value.rounds.length > 0) {
      const finalRound = value.rounds[value.rounds.length - 1];
      const finalMatch = Array.isArray(finalRound) && finalRound.length === 1 ? finalRound[0] : null;
      const previousChampionId = finalMatch && typeof finalMatch.winnerId === "string"
        ? finalMatch.winnerId
        : null;
      const previousChampion = charactersById.get(previousChampionId);
      if (previousChampion && participants.some((participant) => participant && participant.id === previousChampionId)) {
        const storedChampion = storedCharacters.find((character) => (
          character && character.id === previousChampionId
        ));
        if (!storedChampion || !Number.isSafeInteger(storedChampion.tournamentWins)
          || storedChampion.tournamentWins < 0) {
          previousChampion.tournamentWins += 1;
        }
        championAwardedId = previousChampionId;
      }
    }
    return {
      ...value,
      characters,
      participants,
      championAwardedId
    };
  };

  const isValidState = (value) => {
    if (!value || !Array.isArray(value.characters) || value.characters.length > maxCharacters
      || !Array.isArray(value.participants) || value.participants.length > 64
      || (value.view !== "focus" && value.view !== "overview")
      || !(value.championAwardedId === null || typeof value.championAwardedId === "string")
      || !(value.rounds === null || Array.isArray(value.rounds))) {
      return false;
    }

    const characterIds = new Set();
    const characterById = new Map();
    for (const character of value.characters) {
      if (!character || typeof character.id !== "string" || typeof character.name !== "string"
        || typeof character.category !== "string" || character.name.trim() === ""
        || character.category.trim() === "" || character.name.length > 50
        || character.category.length > 50
        || !Number.isSafeInteger(character.tournamentWins) || character.tournamentWins < 0
        || characterIds.has(character.id)) {
        return false;
      }
      characterIds.add(character.id);
      characterById.set(character.id, character);
    }

    const participantIds = new Set();
    for (const participant of value.participants) {
      const character = participant && characterById.get(participant.id);
      if (!participant || typeof participant.id !== "string" || typeof participant.name !== "string"
        || typeof participant.category !== "string" || !character
        || participant.name !== character.name || participant.category !== character.category
        || participantIds.has(participant.id)) {
        return false;
      }
      participantIds.add(participant.id);
    }

    if (value.rounds === null) return true;
    if (value.championAwardedId !== null && !participantIds.has(value.championAwardedId)) return false;
    if (value.participants.length < 2 || value.rounds.length < 1 || value.rounds.length > 6) return false;

    let expectedMatches = value.rounds[0].length;
    if (!Number.isInteger(expectedMatches) || expectedMatches < 1 || expectedMatches > 32
      || (expectedMatches & (expectedMatches - 1)) !== 0) {
      return false;
    }
    for (const round of value.rounds) {
      if (!Array.isArray(round) || round.length !== expectedMatches
        || round.some((match) => !match || !(match.winnerId === null || participantIds.has(match.winnerId)))) {
        return false;
      }
      expectedMatches = Math.floor(expectedMatches / 2);
    }
    return expectedMatches === 0 && value.rounds[value.rounds.length - 1].length === 1;
  };

  try {
    const savedState = window.localStorage.getItem(storageKey);
    if (savedState !== null) {
      const parsedState = normalizeState(JSON.parse(savedState));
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
    saveStateToDatabase();
  };

  const gameApiRequest = async (payload) => {
    const response = await window.fetch("game_api.php", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ ...payload, csrf_token: csrfToken })
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok) {
      throw new Error(result.error || "Database game tidak dapat dihubungi.");
    }
    return result;
  };

  let saveStateTimer = null;
  const saveStateToDatabase = () => {
    window.clearTimeout(saveStateTimer);
    saveStateTimer = window.setTimeout(async () => {
      try {
        await gameApiRequest({ action: "save_state", state });
        clearStorageWarning("local");
      } catch (error) {
        showStorageWarning("Perubahan belum tersimpan ke database. Jangan logout sampai indikator berhasil tersimpan.", "local");
        console.error("Unable to save tournament state to database:", error);
      }
    }, 250);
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
    await gameApiRequest({
      action: "save_media",
      character_id: participantId,
      avatar: media.avatar,
      background: media.background
    });
    clearStorageWarning("media");
  };

  const deleteCharacterMedia = async (participantId) => {
    await updateMediaStore((store) => store.delete(participantId));
    characterMedia.delete(participantId);
    await gameApiRequest({ action: "delete_media", character_id: participantId });
    clearStorageWarning("media");
  };

  const loadCharacterMedia = async () => {
    try {
      const response = await window.fetch("game_api.php", { cache: "no-store" });
      const result = await response.json();
      if (!response.ok) throw new Error(result.error || "Database game tidak dapat dihubungi.");
      characterMedia.clear();
      Object.entries(result.media || {}).forEach(([characterId, media]) => {
        characterMedia.set(characterId, {
          avatar: typeof media.avatar === "string" ? media.avatar : null,
          background: typeof media.background === "string" ? media.background : null
        });
      });
      if (result.state) {
        const parsedState = normalizeState(result.state);
        if (isValidState(parsedState)) {
          state = parsedState;
        } else {
          showStorageWarning("Data turnamen di database tidak valid. Buat bagan baru untuk memulai lagi.", "local");
        }
      } else {
        saveStateToDatabase();
        if (mediaStorageAvailable) {
          try {
            const database = await getMediaDatabase();
            const request = database.transaction(mediaStoreName, "readonly")
              .objectStore(mediaStoreName)
              .getAll();
            const storedCards = await requestResult(request);
            for (const card of storedCards) {
              if (!card || typeof card.participantId !== "string") continue;
              const media = {
                avatar: typeof card.avatar === "string" ? card.avatar : null,
                background: typeof card.background === "string" ? card.background : null
              };
              characterMedia.set(card.participantId, media);
              await gameApiRequest({
                action: "save_media",
                character_id: card.participantId,
                avatar: media.avatar,
                background: media.background
              });
            }
          } catch (migrationError) {
            console.error("Unable to migrate character card images to database:", migrationError);
          }
        }
      }
      if (reconcileTournamentProgress()) persistState();
      clearStorageWarning("media");
    } catch (error) {
      showStorageWarning("Data game database tidak dapat dimuat. Perubahan sementara memakai penyimpanan browser.", "media");
      console.error("Unable to load tournament database:", error);
      if (mediaStorageAvailable) {
        try {
          const database = await getMediaDatabase();
          const request = database.transaction(mediaStoreName, "readonly")
            .objectStore(mediaStoreName)
            .getAll();
          const storedCards = await requestResult(request);
          storedCards.forEach((card) => {
            if (card && typeof card.participantId === "string") {
              const media = {
                avatar: typeof card.avatar === "string" ? card.avatar : null,
                background: typeof card.background === "string" ? card.background : null
              };
              characterMedia.set(card.participantId, media);
              gameApiRequest({
                action: "save_media",
                character_id: card.participantId,
                avatar: media.avatar,
                background: media.background
              }).catch((migrationError) => {
                console.error("Unable to migrate character card image to database:", migrationError);
              });
            }
          });
        } catch (fallbackError) {
          console.error("Unable to load fallback character card images:", fallbackError);
        }
      }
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

  const updateImagePreview = (input, preview, oldUrl, fallbackSource = null) => {
    const image = preview.querySelector("img");
    const placeholder = preview.querySelector("span");
    if (oldUrl) window.URL.revokeObjectURL(oldUrl);
    const file = input.files[0];
    if (!file) {
      if (fallbackSource) {
        image.src = fallbackSource;
        image.hidden = false;
        placeholder.hidden = true;
        preview.classList.add("has-image");
      } else {
        image.removeAttribute("src");
        image.hidden = true;
        placeholder.hidden = false;
        preview.classList.remove("has-image");
      }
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
        if (matchIndex < getRoundDuelCount(roundIndex)) {
          if (!firstPlayerId || !secondPlayerId
            || (match.winnerId !== firstPlayerId && match.winnerId !== secondPlayerId)) {
            match.winnerId = null;
          }
          return;
        }
        if (match.winnerId !== firstPlayerId && match.winnerId !== secondPlayerId) {
          match.winnerId = null;
        }
        if (firstPlayerId && !secondPlayerId) match.winnerId = firstPlayerId;
        else if (!firstPlayerId && secondPlayerId) match.winnerId = secondPlayerId;
        else if (!firstPlayerId && !secondPlayerId) match.winnerId = null;
      });
    });
  };

  const getRoundDuelCount = (roundIndex) => (
    Math.floor(Math.ceil(state.participants.length / (2 ** roundIndex)) / 2)
  );

  const getActiveMatch = () => {
    if (!state.rounds) return null;
    for (let roundIndex = 0; roundIndex < state.rounds.length; roundIndex += 1) {
      const duelCount = getRoundDuelCount(roundIndex);
      for (let matchIndex = 0; matchIndex < duelCount; matchIndex += 1) {
        const [firstPlayerId, secondPlayerId] = getMatchPlayers(roundIndex, matchIndex);
        if (!firstPlayerId || !secondPlayerId) return null;
        if (!state.rounds[roundIndex][matchIndex].winnerId) {
          return { roundIndex, matchIndex, firstPlayerId, secondPlayerId };
        }
      }
    }
    return null;
  };

  const getPreviousCompletedMatch = () => {
    if (!state.rounds) return null;
    const activeMatch = getActiveMatch();
    let previousMatch = null;
    for (let roundIndex = 0; roundIndex < state.rounds.length; roundIndex += 1) {
      for (let matchIndex = 0; matchIndex < getRoundDuelCount(roundIndex); matchIndex += 1) {
        if (activeMatch && (roundIndex > activeMatch.roundIndex
          || (roundIndex === activeMatch.roundIndex && matchIndex >= activeMatch.matchIndex))) {
          return previousMatch;
        }
        if (state.rounds[roundIndex][matchIndex].winnerId) {
          previousMatch = { roundIndex, matchIndex };
        }
      }
    }
    return previousMatch;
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
    const tournamentWins = participant && participant.tournamentWins > 0
      ? participant.tournamentWins
      : 0;
    button.setAttribute("aria-label", tournamentWins
      ? `${options.ariaLabel}, juara turnamen ${tournamentWins} kali`
      : options.ariaLabel);
    button.setAttribute("aria-pressed", String(options.selected));
    if (options.winner) button.classList.add("is-winner");
    if (options.loser) button.classList.add("is-loser");
    if (tournamentWins) button.classList.add("is-premium");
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

    if (tournamentWins) button.append(createPremiumGlassDecoration());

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
    const trophyBadge = createTournamentWinBadge(tournamentWins, "fighter-trophy");
    if (trophyBadge) button.append(trophyBadge);
    return button;
  };

  const adjustTournamentWins = (characterId, change) => {
    const character = state.characters.find((entry) => entry.id === characterId);
    if (!character) return;
    character.tournamentWins = Math.max(0, character.tournamentWins + change);
    state.participants.forEach((participant) => {
      if (participant.id === characterId) participant.tournamentWins = character.tournamentWins;
    });
  };

  const clearFollowingMatchWinners = (roundIndex, matchIndex) => {
    let affectedMatchIndex = matchIndex;
    for (let nextRoundIndex = roundIndex + 1; nextRoundIndex < state.rounds.length; nextRoundIndex += 1) {
      affectedMatchIndex = Math.floor(affectedMatchIndex / 2);
      state.rounds[nextRoundIndex][affectedMatchIndex].winnerId = null;
    }
  };

  const reconcileTournamentProgress = () => {
    if (!state.rounds) return false;
    const previousState = JSON.stringify(state);
    resolveByes();
    const champion = getChampion();
    const championId = champion ? champion.id : null;
    if (championId !== state.championAwardedId) {
      if (state.championAwardedId) adjustTournamentWins(state.championAwardedId, -1);
      if (championId) adjustTournamentWins(championId, 1);
      state.championAwardedId = championId;
    }
    return JSON.stringify(state) !== previousState;
  };

  const createFireworksBurst = (particleCount, minimumDistance) => {
    const burst = document.createElement("span");
    burst.className = "winner-fireworks";
    burst.setAttribute("aria-hidden", "true");
    const colors = ["#facc15", "#fb7185", "#38bdf8", "#a3e635", "#fff"];
    for (let index = 0; index < particleCount; index += 1) {
      const angle = (Math.PI * 2 * index) / particleCount;
      const distance = minimumDistance + (index % 3) * 8;
      const particle = document.createElement("i");
      particle.style.setProperty("--burst-x", `${Math.cos(angle) * distance}px`);
      particle.style.setProperty("--burst-y", `${Math.sin(angle) * distance}px`);
      particle.style.setProperty("--burst-color", colors[index % colors.length]);
      particle.style.setProperty("--burst-delay", `${(index % 4) * 25}ms`);
      burst.append(particle);
    }
    return burst;
  };

  const celebrateWinnerCard = (roundIndex, matchIndex, winnerId) => {
    const winner = participantById(winnerId);
    const stageCelebration = document.createElement("div");
    stageCelebration.className = "winner-stage-celebration";
    stageCelebration.setAttribute("aria-hidden", "true");
    const title = document.createElement("strong");
    title.textContent = `✦ ${winner ? winner.name : "MENANG"} MENANG! ✦`;
    stageCelebration.append(title, createFireworksBurst(20, 42));
    duelStage.append(stageCelebration);
    window.setTimeout(() => stageCelebration.remove(), 1300);

    window.requestAnimationFrame(() => {
      const matchNode = bracket.querySelector(
        `.bracket-match[data-round="${roundIndex}"][data-match="${matchIndex}"]`
      );
      const winnerCard = matchNode && matchNode.querySelector(".match-player.is-winner");
      if (!winnerCard) return;

      winnerCard.classList.add("is-celebrating");
      winnerCard.append(createFireworksBurst(12, 26));
      window.setTimeout(() => {
        const fireworks = winnerCard.querySelector(".winner-fireworks");
        if (fireworks) fireworks.remove();
        winnerCard.classList.remove("is-celebrating");
      }, 1100);
    });
  };

  const chooseWinner = (roundIndex, matchIndex, winnerId) => {
    const match = state.rounds[roundIndex][matchIndex];
    if (match.winnerId === winnerId) return;
    match.winnerId = winnerId;

    clearFollowingMatchWinners(roundIndex, matchIndex);
    resolveByes();
    const champion = getChampion();
    const championId = champion ? champion.id : null;
    if (championId !== state.championAwardedId) {
      if (state.championAwardedId) adjustTournamentWins(state.championAwardedId, -1);
      if (championId) adjustTournamentWins(championId, 1);
      state.championAwardedId = championId;
    }
    persistState();
    const winner = participantById(winnerId);
    if (champion) {
      const savedChampion = state.characters.find((character) => character.id === champion.id);
      const winCount = savedChampion ? savedChampion.tournamentWins : 1;
      setFeedback(`Juara turnamen ke-${winCount}: ${champion.name}!`, "success");
    } else {
      setFeedback(`${winner ? winner.name : "Peserta"} menang! Bagan diperbarui.`, "success");
    }
    render();
    celebrateWinnerCard(roundIndex, matchIndex, winnerId);
  };

  const resetCharacterForm = () => {
    editingCharacterId = null;
    nameInput.value = "";
    categoryInput.value = "";
    avatarInput.value = "";
    backgroundInput.value = "";
    avatarPreviewUrl = updateImagePreview(avatarInput, avatarPreview, avatarPreviewUrl);
    backgroundPreviewUrl = updateImagePreview(backgroundInput, backgroundPreview, backgroundPreviewUrl);
    renderCharacterForm();
  };

  const editCharacter = (characterId) => {
    const character = state.characters.find((entry) => entry.id === characterId);
    if (!character || savingCharacter) return;

    editingCharacterId = characterId;
    nameInput.value = character.name;
    categoryInput.value = character.category;
    avatarInput.value = "";
    backgroundInput.value = "";
    const media = characterMedia.get(characterId);
    avatarPreviewUrl = updateImagePreview(avatarInput, avatarPreview, avatarPreviewUrl, media && media.avatar);
    backgroundPreviewUrl = updateImagePreview(
      backgroundInput,
      backgroundPreview,
      backgroundPreviewUrl,
      media && media.background
    );
    expandedCategories.add(character.category);
    expandedCharacterId = characterId;
    render();
    setFeedback(`Mengedit kartu ${character.name}. Gambar lama tetap dipakai jika tidak memilih pengganti.`, "");
    form.scrollIntoView({ behavior: "smooth", block: "center" });
    nameInput.focus();
    nameInput.select();
  };

  const cancelCharacterEdit = () => {
    if (!editingCharacterId || savingCharacter) return;
    resetCharacterForm();
    setFeedback("Edit kartu dibatalkan.", "");
    render();
  };

  const renderCharacterLibrary = () => {
    const categories = Array.from(new Set(state.characters.map((character) => character.category)))
      .sort((first, second) => first.localeCompare(second, "id"));
    const selectedCategory = categoryFilter.value;
    categoryFilter.replaceChildren();
    const allCategoriesOption = document.createElement("option");
    allCategoriesOption.value = "";
    allCategoriesOption.textContent = "Semua kategori";
    categoryFilter.append(allCategoriesOption);
    categories.forEach((category) => {
      const option = document.createElement("option");
      option.value = category;
      option.textContent = category;
      categoryFilter.append(option);
    });
    categoryFilter.value = categories.includes(selectedCategory) ? selectedCategory : "";

    const query = librarySearch.value.trim().toLocaleLowerCase("id");
    const visibleCharacters = state.characters.filter((character) => (
      (!query || `${character.name} ${character.category}`.toLocaleLowerCase("id").includes(query))
      && (!categoryFilter.value || character.category === categoryFilter.value)
    ));
    characterCount.textContent = `${state.characters.length} karakter`;
    characterLibrary.replaceChildren();
    characterLibraryEmpty.hidden = visibleCharacters.length !== 0;
    if (visibleCharacters.length === 0) {
      characterLibraryEmpty.textContent = state.characters.length === 0
        ? "Belum ada kartu tersimpan. Buat kartu karakter di atas terlebih dahulu."
        : "Tidak ada kartu yang cocok dengan pencarian atau kategori ini.";
    }

    expandedCategories.forEach((category) => {
      if (!categories.includes(category)) expandedCategories.delete(category);
    });
    const visibleCategories = Array.from(new Set(visibleCharacters.map((character) => character.category)))
      .sort((first, second) => first.localeCompare(second, "id"));
    const charactersByCategory = new Map(visibleCategories.map((category) => [category, []]));
    visibleCharacters.forEach((character) => charactersByCategory.get(character.category).push(character));

    let detailIndex = 0;
    visibleCategories.forEach((categoryName, categoryIndex) => {
      const categoryCharacters = charactersByCategory.get(categoryName);
      const categoryGroup = document.createElement("section");
      categoryGroup.className = "character-library-category-group";
      const categoryToggle = document.createElement("button");
      categoryToggle.type = "button";
      categoryToggle.className = "character-library-category-toggle";

      const categoryTitle = document.createElement("strong");
      categoryTitle.className = "character-library-category-title";
      categoryTitle.textContent = categoryName;
      const categoryCount = document.createElement("span");
      categoryCount.className = "character-library-category-count";
      categoryCount.textContent = String(categoryCharacters.length);
      const categoryChevron = document.createElement("span");
      categoryChevron.className = "character-library-category-chevron";
      categoryChevron.setAttribute("aria-hidden", "true");
      categoryToggle.append(categoryTitle, categoryCount, categoryChevron);

      const categoryItems = document.createElement("div");
      categoryItems.className = "character-library-category-items";
      categoryItems.id = `character-category-items-${categoryIndex}`;
      const categoryExpanded = Boolean(query) || categoryFilter.value === categoryName
        || expandedCategories.has(categoryName);
      categoryItems.hidden = !categoryExpanded;
      categoryToggle.setAttribute("aria-expanded", String(categoryExpanded));
      categoryToggle.setAttribute("aria-controls", categoryItems.id);
      categoryToggle.addEventListener("click", () => {
        const shouldExpand = categoryItems.hidden;
        categoryItems.hidden = !shouldExpand;
        categoryToggle.setAttribute("aria-expanded", String(shouldExpand));
        if (shouldExpand) {
          expandedCategories.add(categoryName);
        } else {
          expandedCategories.delete(categoryName);
          if (categoryCharacters.some((character) => character.id === expandedCharacterId)) {
            expandedCharacterId = null;
            categoryItems.querySelectorAll(".character-library-details").forEach((panel) => {
              panel.hidden = true;
            });
            categoryItems.querySelectorAll(".character-library-summary").forEach((button) => {
              button.setAttribute("aria-expanded", "false");
            });
          }
        }
      });

      categoryCharacters.forEach((character) => {
        const entry = document.createElement("article");
        entry.className = "character-library-entry";
        const isRegistered = state.participants.some((participant) => participant.id === character.id);
        const isExpanded = expandedCharacterId === character.id;
        const summary = document.createElement("button");
        summary.type = "button";
        summary.className = "character-library-summary";
        summary.classList.toggle("has-championships", character.tournamentWins > 0);
        summary.classList.toggle("is-registered", isRegistered);
        summary.setAttribute("aria-expanded", String(isExpanded));

        const summaryCopy = document.createElement("span");
        summaryCopy.className = "character-library-summary-copy";
        const summaryTitle = document.createElement("span");
        summaryTitle.className = "character-library-summary-title";
        const summaryName = document.createElement("strong");
        summaryName.className = "character-library-summary-name";
        summaryName.textContent = character.name;
        summaryTitle.append(summaryName);
        const summaryTrophy = createTournamentWinBadge(character.tournamentWins, "character-trophy-count");
        if (summaryTrophy) summaryTitle.append(summaryTrophy);
        summaryCopy.append(summaryTitle);

        const summaryStatus = isRegistered ? document.createElement("span") : null;
        if (summaryStatus) {
          summaryStatus.className = "character-library-summary-status";
          summaryStatus.textContent = "Di bagan";
        }
        const chevron = document.createElement("span");
        chevron.className = "character-library-chevron";
        chevron.setAttribute("aria-hidden", "true");
        summary.append(summaryCopy);
        if (summaryStatus) summary.append(summaryStatus);
        summary.append(chevron);

        const details = document.createElement("div");
        details.className = "character-library-details";
        details.id = `character-card-details-${detailIndex}`;
        detailIndex += 1;
        details.hidden = !isExpanded;
        summary.setAttribute("aria-controls", details.id);
        summary.addEventListener("click", () => {
          const shouldExpand = expandedCharacterId !== character.id;
          characterLibrary.querySelectorAll(".character-library-details").forEach((panel) => {
            panel.hidden = true;
          });
          characterLibrary.querySelectorAll(".character-library-summary").forEach((button) => {
            button.setAttribute("aria-expanded", "false");
          });
          expandedCharacterId = shouldExpand ? character.id : null;
          details.hidden = !shouldExpand;
          summary.setAttribute("aria-expanded", String(shouldExpand));
        });

        const card = document.createElement("article");
        card.className = "character-library-card";
        card.classList.toggle("is-premium", character.tournamentWins > 0);
        const media = characterMedia.get(character.id);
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

        if (character.tournamentWins > 0) {
          card.append(createPremiumGlassDecoration());
          const premiumMark = document.createElement("span");
          premiumMark.className = "character-premium-mark";
          premiumMark.textContent = "✦ PREMIUM";
          premiumMark.setAttribute("aria-label", "Kartu premium, pemenang turnamen");
          card.append(premiumMark);
        }

        const content = document.createElement("div");
        content.className = "character-library-content";
        if (media && media.avatar) {
          const avatar = document.createElement("img");
          avatar.className = "character-library-avatar";
          avatar.src = media.avatar;
          avatar.alt = "";
          avatar.draggable = false;
          content.append(avatar);
        } else {
          const emblem = document.createElement("span");
          emblem.className = "character-library-emblem";
          emblem.textContent = character.name.trim().charAt(0).toLocaleUpperCase("id");
          emblem.setAttribute("aria-hidden", "true");
          content.append(emblem);
        }

        const name = document.createElement("strong");
        name.className = "character-library-name";
        name.textContent = character.name;
        const trophyBadge = createTournamentWinBadge(character.tournamentWins, "character-card-trophy");
        const category = document.createElement("span");
        category.className = "character-library-category";
        category.textContent = character.category;
        content.append(name);
        if (trophyBadge) content.append(trophyBadge);
        content.append(category);

        const actions = document.createElement("div");
        actions.className = "character-library-actions";
        const editCardButton = document.createElement("button");
        editCardButton.type = "button";
        editCardButton.className = "btn btn-sm btn-outline-secondary";
        editCardButton.textContent = "Edit kartu";
        editCardButton.disabled = savingCharacter;
        editCardButton.addEventListener("click", () => editCharacter(character.id));

        const addButton = document.createElement("button");
        addButton.type = "button";
        addButton.className = "btn btn-sm btn-success";
        addButton.textContent = isRegistered ? "Sudah di bagan" : "Daftarkan ke bagan";
        addButton.disabled = isRegistered || Boolean(state.rounds) || savingCharacter
          || state.participants.length >= 64;
        addButton.addEventListener("click", () => addCharacterToBracket(character.id));

        const deleteButton = document.createElement("button");
        deleteButton.type = "button";
        deleteButton.className = "btn btn-sm btn-outline-light character-delete-button";
        deleteButton.textContent = "Hapus kartu";
        deleteButton.disabled = isRegistered || savingCharacter;
        deleteButton.title = isRegistered ? "Hapus dari daftar bagan terlebih dahulu" : "Hapus kartu dari koleksi";
        deleteButton.addEventListener("click", () => deleteCharacter(character.id));
        actions.append(editCardButton, addButton, deleteButton);
        card.append(content, actions);
        details.append(card);
        entry.append(summary, details);
        categoryItems.append(entry);
      });
      categoryGroup.append(categoryToggle, categoryItems);
      characterLibrary.append(categoryGroup);
    });
  };

  const saveCharacter = async () => {
    const name = nameInput.value.trim();
    const category = categoryInput.value.trim();
    const characterToEdit = editingCharacterId
      ? state.characters.find((character) => character.id === editingCharacterId)
      : null;
    if (!name || !category) {
      setFeedback("Isi nama karakter dan kategori anime terlebih dahulu.", "error");
      return;
    }
    if (name.length > 50 || category.length > 50) {
      setFeedback("Nama karakter dan kategori maksimal 50 karakter.", "error");
      return;
    }
    if (editingCharacterId && !characterToEdit) {
      resetCharacterForm();
      setFeedback("Kartu yang akan diedit tidak ditemukan. Pilih kartu lagi dari koleksi.", "error");
      render();
      return;
    }
    if (!characterToEdit && state.characters.length >= maxCharacters) {
      setFeedback(`Koleksi sudah mencapai batas ${maxCharacters} kartu.`, "error");
      return;
    }
    const normalizedName = name.toLocaleLowerCase("id");
    const normalizedCategory = category.toLocaleLowerCase("id");
    if (state.characters.some((character) => (
      character.id !== editingCharacterId
      && character.name.trim().toLocaleLowerCase("id") === normalizedName
      && character.category.trim().toLocaleLowerCase("id") === normalizedCategory
    ))) {
      setFeedback("Nama tersebut sudah tersimpan pada kategori anime itu.", "error");
      return;
    }
    if (savingCharacter) return;

    let id;
    if (characterToEdit) {
      id = characterToEdit.id;
    } else if (window.crypto && typeof window.crypto.randomUUID === "function") {
      id = window.crypto.randomUUID();
    } else {
      id = `character-${Date.now()}-${Math.random().toString(36).slice(2)}`;
    }
    savingCharacter = true;
    render();

    try {
      const avatarFile = avatarInput.files[0];
      const backgroundFile = backgroundInput.files[0];
      const [avatar, background] = await Promise.all([
        imageFileToDataUrl(avatarFile, "Foto profil", 360),
        imageFileToDataUrl(backgroundFile, "Background kartu", 960)
      ]);
      const previousMedia = characterMedia.get(id) || { avatar: null, background: null };
      const media = {
        avatar: avatar || previousMedia.avatar,
        background: background || previousMedia.background
      };
      if (avatarFile || backgroundFile) {
        try {
          await storeCharacterMedia(id, media);
        } catch (error) {
          showStorageWarning("Gambar kartu gagal disimpan. Coba lagi atau lanjutkan tanpa gambar.", "media");
          console.error("Unable to save character card images:", error);
          throw new Error("Penyimpanan gambar karakter gagal. Periksa ruang dan izin penyimpanan browser.");
        }
      }

      if (characterToEdit) {
        characterToEdit.name = name;
        characterToEdit.category = category;
        state.participants.forEach((participant) => {
          if (participant.id === id) Object.assign(participant, characterToEdit);
        });
        expandedCategories.add(category);
        expandedCharacterId = id;
        librarySearch.value = "";
        categoryFilter.value = category;
      } else {
        state.characters.push({ id, name, category, tournamentWins: 0 });
      }
      resetCharacterForm();
      persistState();
      setFeedback(characterToEdit
        ? `Kartu ${name} · ${category} berhasil diperbarui.`
        : `Kartu ${name} · ${category} disimpan. Cari di koleksi untuk mendaftarkannya ke bagan.`,
      "success");
    } catch (error) {
      setFeedback(error instanceof Error ? error.message : "Kartu karakter gagal disimpan.", "error");
    } finally {
      savingCharacter = false;
      render();
    }
    nameInput.focus();
  };

  const addCharacterToBracket = (characterId) => {
    const character = state.characters.find((entry) => entry.id === characterId);
    if (!character || state.rounds || savingCharacter) return;
    if (state.participants.length >= 64) {
      setFeedback("Maksimal 64 peserta untuk satu bagan.", "error");
      return;
    }
    if (state.participants.some((participant) => participant.id === characterId)) {
      setFeedback("Karakter ini sudah terdaftar di bagan.", "error");
      return;
    }
    state.participants.push({ ...character });
    persistState();
    setFeedback(`${character.name} (${character.category}) didaftarkan ke bagan.`, "success");
    render();
  };

  const deleteCharacter = async (characterId) => {
    const character = state.characters.find((entry) => entry.id === characterId);
    if (!character || savingCharacter) return;
    if (state.participants.some((participant) => participant.id === characterId)) {
      setFeedback("Hapus karakter dari daftar peserta bagan sebelum menghapus kartunya.", "error");
      return;
    }
    if (!window.confirm(`Hapus kartu ${character.name} dari koleksi?`)) return;

    state.characters = state.characters.filter((entry) => entry.id !== characterId);
    if (expandedCharacterId === characterId) expandedCharacterId = null;
    persistState();
    setFeedback(`Kartu ${character.name} dihapus dari koleksi.`, "");
    render();
    if (mediaStorageAvailable) {
      try {
        await deleteCharacterMedia(characterId);
      } catch (error) {
        showStorageWarning("Kartu dihapus, tetapi gambar gagal dibersihkan dari penyimpanan browser.", "media");
        console.error("Unable to delete character card images:", error);
      }
    }
  };

  const renderCharacterForm = () => {
    nameInput.disabled = savingCharacter;
    categoryInput.disabled = savingCharacter;
    avatarInput.disabled = savingCharacter;
    backgroundInput.disabled = savingCharacter;
    saveCharacterButton.disabled = savingCharacter;
    const saveLabel = editingCharacterId ? "Simpan perubahan" : "Simpan kartu karakter";
    const savingLabel = editingCharacterId ? "Menyimpan perubahan..." : "Menyimpan kartu...";
    saveCharacterButton.textContent = savingCharacter ? savingLabel : saveLabel;
    cancelCharacterEditButton.hidden = !editingCharacterId;
    cancelCharacterEditButton.disabled = savingCharacter;
  };

  const renderRoster = () => {
    roster.replaceChildren();
    participantCount.textContent = `${state.participants.length} peserta`;
    const canEdit = !state.rounds;
    startButton.disabled = savingCharacter || state.participants.length < 2;
    startButton.textContent = state.rounds ? "Buat ulang bagan" : "Buat bagan turnamen";
    editButton.hidden = !state.rounds;
    clearButton.hidden = state.participants.length === 0;
    clearButton.disabled = savingCharacter;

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
      empty.textContent = "Belum ada peserta. Pilih kartu dari koleksi karakter di atas.";
      roster.append(empty);
      return;
    }

    state.participants.forEach((participant, index) => {
      const card = document.createElement("div");
      card.className = "participant-roster-card";
      card.classList.toggle("is-premium", participant.tournamentWins > 0);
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

      if (participant.tournamentWins > 0) card.append(createPremiumGlassDecoration());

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
      const category = document.createElement("small");
      category.className = "participant-roster-category";
      category.textContent = participant.category;
      content.append(name, category);
      const trophyBadge = createTournamentWinBadge(
        participant.tournamentWins,
        "participant-roster-trophy"
      );
      if (trophyBadge) content.append(trophyBadge);
      card.append(content);

      if (canEdit) {
        const removeButton = document.createElement("button");
        removeButton.type = "button";
        removeButton.className = "participant-remove";
        removeButton.setAttribute("aria-label", `Hapus peserta ${participant.name} dari bagan`);
        removeButton.textContent = "×";
        removeButton.addEventListener("click", () => {
          state.participants = state.participants.filter((entry) => entry.id !== participant.id);
          persistState();
          setFeedback(`${participant.name} dihapus dari daftar bagan. Kartu tetap tersimpan di koleksi.`, "");
          render();
        });
        card.append(removeButton);
      }
      roster.append(card);
    });
  };

  const renderDuelStage = (activeMatch = getActiveMatch()) => {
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
      const championCard = createPlayerButton(champion, {
        className: "duel-fighter champion-showcase-card",
        disabled: true,
        selected: true,
        winner: true,
        placeholder: "Juara",
        ariaLabel: `${champion.name}, juara turnamen`
      });
      const caption = document.createElement("span");
      caption.textContent = "Semua pertandingan telah selesai.";
      duelStage.append(trophy, title, championCard, caption);
      return;
    }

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
    caption.textContent = `Pertandingan ${activeMatch.matchIndex + 1} dari ${getRoundDuelCount(activeMatch.roundIndex)} · klik kartu pemenang`;
    heading.append(title, caption);

    const showdown = document.createElement("div");
    showdown.className = "duel-showdown";
    const playerIds = [activeMatch.firstPlayerId, activeMatch.secondPlayerId];
    const duelParticipants = playerIds.map((playerId) => participantById(playerId));
    const isNarutoDuel = duelParticipants.some((participant) => (
      participant && participant.category.toLocaleLowerCase("id").includes("naruto")
    ));
    playerIds.forEach((playerId, index) => {
      const participant = duelParticipants[index];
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
        clash.className = isNarutoDuel ? "kunai-clash" : "sword-clash";
        clash.setAttribute("role", "img");
        clash.setAttribute("aria-label", isNarutoDuel ? "Dua kunai beradu" : "Dua pedang beradu");
        if (isNarutoDuel) {
          ["left", "right"].forEach((side) => {
            const kunai = document.createElement("span");
            kunai.className = `kunai kunai-${side}`;
            kunai.setAttribute("aria-hidden", "true");
            ["ring", "handle", "guard", "blade"].forEach((part) => {
              const piece = document.createElement("span");
              piece.className = `kunai-${part}`;
              kunai.append(piece);
            });
            clash.append(kunai);
          });
          const impact = document.createElement("span");
          impact.className = "kunai-impact";
          impact.setAttribute("aria-hidden", "true");
          impact.textContent = "✦";
          clash.append(impact);
          const versus = document.createElement("span");
          versus.className = "duel-vs";
          versus.setAttribute("aria-hidden", "true");
          versus.textContent = "VS";
          clash.append(versus);
        } else {
          ["left", "right"].forEach((side) => {
            const sword = document.createElement("span");
            sword.className = `sword sword-${side}`;
            sword.setAttribute("aria-hidden", "true");
            sword.textContent = "⚔";
            clash.append(sword);
          });
          const versus = document.createElement("span");
          versus.className = "duel-vs";
          versus.setAttribute("aria-hidden", "true");
          versus.textContent = "VS";
          clash.append(versus);
        }
        showdown.append(clash);
      }
    });
    duelStage.append(heading, showdown);
  };

  const createMatchNode = (roundIndex, matchIndex, activeMatch) => {
    const [firstPlayerId, secondPlayerId] = getMatchPlayers(roundIndex, matchIndex);
    const match = state.rounds[roundIndex][matchIndex];
    const firstPlayer = participantById(firstPlayerId);
    const secondPlayer = participantById(secondPlayerId);
    const node = document.createElement("article");
    node.className = "bracket-match";
    if (activeMatch && activeMatch.roundIndex === roundIndex && activeMatch.matchIndex === matchIndex) {
      node.classList.add("is-active");
      node.setAttribute("aria-current", "true");
    }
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
      const loser = matchFinished && entry.id !== null && !winner;
      const button = createPlayerButton(entry.player, {
        className: "match-player",
        disabled: !hasDuel,
        selected: winner,
        winner,
        loser,
        placeholder: (firstPlayerId || secondPlayerId) ? "BYE" : "Menunggu peserta",
        ariaLabel: entry.player
          ? matchFinished
            ? `${entry.player.name} ${winner ? "menang" : "kalah"} di ${roundName(roundIndex)}`
            : `Pilih ${entry.player.name} sebagai pemenang ${roundName(roundIndex)}`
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
      bracketInstructions.textContent = "Daftarkan minimal dua kartu dari koleksi untuk membuat bagan.";
      renderDuelStage(null);
      return;
    }

    const activeMatch = getActiveMatch();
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
      round.forEach((match, matchIndex) => matches.append(createMatchNode(roundIndex, matchIndex, activeMatch)));
      column.append(title, matches);
      bracket.append(column);
    });

    bracketInstructions.textContent = getChampion()
      ? "Turnamen selesai. Pemenang setiap pertandingan tersimpan di bagan."
      : "Pertandingan aktif berurutan otomatis. Klik kartu peserta untuk menentukan pemenang dan membuka duel berikutnya.";
    renderDuelStage(activeMatch);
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

  const renderTournamentActions = () => {
    const hasTournament = Boolean(state.rounds);
    previousMatchButton.hidden = !hasTournament;
    resetTournamentButton.hidden = !hasTournament;
    previousMatchButton.disabled = !getPreviousCompletedMatch();
    resetTournamentButton.disabled = savingCharacter;
  };

  const render = () => {
    renderCharacterForm();
    renderCharacterLibrary();
    renderRoster();
    renderBracket();
    renderView();
    renderTournamentActions();
  };

  form.addEventListener("submit", (event) => {
    event.preventDefault();
    saveCharacter();
  });
  cancelCharacterEditButton.addEventListener("click", cancelCharacterEdit);
  librarySearch.addEventListener("input", () => {
    expandedCharacterId = null;
    expandedCategories.clear();
    renderCharacterLibrary();
  });
  categoryFilter.addEventListener("change", () => {
    expandedCharacterId = null;
    expandedCategories.clear();
    if (categoryFilter.value) expandedCategories.add(categoryFilter.value);
    renderCharacterLibrary();
  });
  avatarInput.addEventListener("change", () => {
    const media = editingCharacterId ? characterMedia.get(editingCharacterId) : null;
    avatarPreviewUrl = updateImagePreview(
      avatarInput,
      avatarPreview,
      avatarPreviewUrl,
      media && media.avatar
    );
  });
  backgroundInput.addEventListener("change", () => {
    const media = editingCharacterId ? characterMedia.get(editingCharacterId) : null;
    backgroundPreviewUrl = updateImagePreview(
      backgroundInput,
      backgroundPreview,
      backgroundPreviewUrl,
      media && media.background
    );
  });

  startButton.addEventListener("click", () => {
    if (savingCharacter || state.participants.length < 2) return;
    if (state.rounds && !window.confirm("Buat ulang bagan? Hasil pertandingan yang sekarang akan dihapus.")) return;

    const slotCount = nextPowerOfTwo(state.participants.length);
    const roundCount = Math.log2(slotCount);
    state.championAwardedId = null;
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
    state.championAwardedId = null;
    persistState();
    setFeedback("Bagan dihapus. Sekarang kamu bisa mengubah daftar peserta.", "");
    render();
  });

  clearButton.addEventListener("click", () => {
    if (savingCharacter) return;
    if (!window.confirm("Kosongkan peserta dan hasil bagan? Koleksi karakter tetap tersimpan.")) return;
    state.participants = [];
    state.rounds = null;
    state.view = "focus";
    state.championAwardedId = null;
    persistState();
    setFeedback("Daftar peserta bagan dikosongkan. Koleksi karakter tetap tersimpan.", "");
    render();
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
  previousMatchButton.addEventListener("click", () => {
    const previousMatch = getPreviousCompletedMatch();
    if (!previousMatch) return;
    const matchLabel = `${roundName(previousMatch.roundIndex)} · pertandingan ${previousMatch.matchIndex + 1}`;
    if (!window.confirm(`Kembali ke ${matchLabel}? Hasil match ini dan match lanjutan yang bergantung padanya akan direset.`)) return;

    state.rounds[previousMatch.roundIndex][previousMatch.matchIndex].winnerId = null;
    clearFollowingMatchWinners(previousMatch.roundIndex, previousMatch.matchIndex);
    reconcileTournamentProgress();
    persistState();
    setFeedback(`Kembali ke ${matchLabel}. Pilih pemenang yang benar untuk melanjutkan.`, "");
    render();
  });
  resetTournamentButton.addEventListener("click", () => {
    if (!state.rounds || !window.confirm(
      "Reset turnamen dari awal? Semua hasil dan juara turnamen ini akan dihapus. Peserta dan koleksi karakter tetap tersimpan."
    )) return;

    if (state.championAwardedId) adjustTournamentWins(state.championAwardedId, -1);
    state.championAwardedId = null;
    state.rounds.forEach((round) => round.forEach((match) => {
      match.winnerId = null;
    }));
    state.view = "focus";
    resolveByes();
    persistState();
    setFeedback("Turnamen direset dari awal. Peserta dan koleksi karakter tetap tersimpan.", "");
    render();
  });
  window.addEventListener("resize", () => window.requestAnimationFrame(drawConnectors));

  render();
  loadCharacterMedia();
});
