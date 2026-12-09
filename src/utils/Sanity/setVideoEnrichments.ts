// Записва генерираните описания и теми от `video-enrichments.json` и
// `playlist-enrichments.json` в Sanity.
//
// Правила:
//   - описание се записва само ако полето е празно;
//   - темите се добавят към съществуващите (нищо не се трие);
//   - липсващите теми се създават като `topic` документи;
//   - видеата се намират по YouTube ID от `URL`, плейлистите — по заглавие
//     (сравнение без кавички, регистър и излишни интервали);
//   - първо може да се пусне проверка (dry run), която само логва.

import { extractYouTubeId } from 'src/utils/extractVideoId';

import { client, SanityReference } from './constants';
import playlistEnrichments from './playlist-enrichments.json';
import videoEnrichments from './video-enrichments.json';

type Enrichment = {
  description: string;
  topics: string[];
};

type VideoDocument = {
  _id: string;
  title?: string | null;
  URL?: string | null;
  description?: string | null;
  topicIds: (string | null)[];
};

type PlaylistDocument = {
  _id: string;
  _type: string;
  title?: string | null;
  description?: string | null;
  topicIds: (string | null)[];
};

type TopicDocument = {
  _id: string;
  title?: string | null;
};

type RunOptions = {
  /** true = само показва какво ще се промени, без запис */
  dryRun?: boolean;
};

const VIDEOS_QUERY = `*[_type == "link" && type == "video" && isResource != true] {
  _id,
  title,
  URL,
  description,
  "topicIds": topics[]._ref
}`;

const PLAYLISTS_QUERY = `*[
  _type in ["playlist", "link"]
  && isResource != true
] {
  _id,
  _type,
  title,
  description,
  "topicIds": topics[]._ref
}`;

// extractYouTubeId не познава /shorts/ URL-и.
const SHORTS_URL_RE = /youtube\.com\/shorts\/([^"&?/\s]+)/i;

const getYouTubeId = (url?: string | null): string => {
  if (!url) return '';

  const shortsMatch = url.match(SHORTS_URL_RE);

  return shortsMatch ? shortsMatch[1] : extractYouTubeId(url);
};

/** Сравнение на заглавия: без кавички, регистър и излишни интервали. */
const normalizeTitle = (value: string): string =>
  value
    .toLowerCase()
    .replace(/[„“"«»'’`]/g, '')
    .replace(/\s+/g, ' ')
    .trim();

const hasDescription = (value?: string | null): boolean =>
  !!value && value.trim().length > 0;

const toReference = (topicId: string, key: string): SanityReference => ({
  _type: 'reference',
  _ref: topicId,
  _key: `${key}-${topicId}`.replace(/[^a-zA-Z0-9-]/g, '').slice(0, 60)
});

/**
 * Връща Map „нормализирано заглавие → _id“ за всички теми и създава
 * липсващите (освен при dry run, където само ги отчита).
 */
const prepareTopics = async (titles: string[], dryRun: boolean) => {
  const topics = await client.fetch<TopicDocument[]>(
    `*[_type == "topic"] { _id, title }`
  );

  const topicIdByTitle = new Map<string, string>(
    topics
      .filter((topic) => topic.title)
      .map((topic) => [normalizeTitle(topic.title as string), topic._id])
  );

  const created: string[] = [];

  for (const title of titles) {
    const key = normalizeTitle(title);

    if (topicIdByTitle.has(key)) continue;

    created.push(title);

    if (!dryRun) {
      const document = await client.create({ _type: 'topic', title });
      topicIdByTitle.set(key, document._id);
    }
  }

  return { topicIdByTitle, created };
};

const uniqueTopicTitles = (entries: Enrichment[]): string[] => [
  ...new Set(entries.flatMap((entry) => entry.topics))
];

const logHeader = (title: string) => {
  console.log(`\n${'='.repeat(60)}`);
  console.log(title);
  console.log('='.repeat(60));
};

export async function setVideoEnrichments(
  options: RunOptions = {}
): Promise<void> {
  const dryRun = options.dryRun ?? true;

  logHeader(
    `Описания и теми за ВИДЕА ${dryRun ? '(проверка, без запис)' : '(ЗАПИС)'}`
  );

  try {
    const entries = videoEnrichments as (Enrichment & { videoId: string })[];
    const videos = await client.fetch<VideoDocument[]>(VIDEOS_QUERY);

    const videoByYouTubeId = new Map<string, VideoDocument>();

    for (const video of videos) {
      const videoId = getYouTubeId(video.URL);
      if (videoId && !videoByYouTubeId.has(videoId)) {
        videoByYouTubeId.set(videoId, video);
      }
    }

    const { topicIdByTitle, created } = await prepareTopics(
      uniqueTopicTitles(entries),
      dryRun
    );

    let updated = 0;
    let skipped = 0;
    let missing = 0;

    const summary: {
      видео: string;
      описание: string;
      нови_теми: string;
    }[] = [];

    for (const entry of entries) {
      const video = videoByYouTubeId.get(entry.videoId);

      if (!video) {
        missing++;
        console.warn(`  ! Няма видео за ${entry.videoId}`);
        continue;
      }

      const existingTopicIds = new Set(
        (video.topicIds ?? []).filter((id): id is string => !!id)
      );

      const newReferences = entry.topics
        .map((title) => topicIdByTitle.get(normalizeTitle(title)))
        .filter((id): id is string => !!id)
        .filter((id) => !existingTopicIds.has(id))
        .map((id, index) =>
          toReference(id, `${video._id}-${index}`)
        );

      const setDescription =
        !hasDescription(video.description) && !!entry.description.trim();

      if (!setDescription && newReferences.length === 0) {
        skipped++;
        continue;
      }

      summary.push({
        видео: (video.title ?? video._id).slice(0, 50),
        описание: setDescription ? 'да' : 'има',
        нови_теми: newReferences.length ? String(newReferences.length) : '-'
      });

      if (dryRun) {
        updated++;
        continue;
      }

      let patch = client.patch(video._id);

      if (setDescription) {
        patch = patch.set({ description: entry.description.trim() });
      }

      if (newReferences.length > 0) {
        patch = patch.setIfMissing({ topics: [] }).append('topics', newReferences);
      }

      try {
        await patch.commit();
        updated++;
      } catch (error) {
        console.error(`  ❌ ${video._id}:`, error);
      }
    }

    console.table(summary);

    console.log(`\nВидеа: ${entries.length}`);
    console.log(`  - ${dryRun ? 'за запис' : 'обновени'}: ${updated}`);
    console.log(`  - без промяна: ${skipped}`);
    console.log(`  - без намерен документ: ${missing}`);

    if (created.length > 0) {
      console.log(
        `\n${dryRun ? 'Ще бъдат създадени' : 'Създадени'} теми: ${created.length}`
      );
      console.log(`  ${created.join(', ')}`);
    }
  } catch (error) {
    console.error('❌ Error in setVideoEnrichments:', error);
  }
}

export async function setPlaylistEnrichments(
  options: RunOptions = {}
): Promise<void> {
  const dryRun = options.dryRun ?? true;

  logHeader(
    `Описания и теми за ПЛЕЙЛИСТИ ${dryRun ? '(проверка, без запис)' : '(ЗАПИС)'}`
  );

  try {
    const entries = playlistEnrichments as (Enrichment & { title: string })[];
    const playlists = await client.fetch<PlaylistDocument[]>(PLAYLISTS_QUERY);

    const playlistsByTitle = new Map<string, PlaylistDocument[]>();

    for (const playlist of playlists) {
      if (!playlist.title) continue;

      const key = normalizeTitle(playlist.title);
      const list = playlistsByTitle.get(key) ?? [];
      list.push(playlist);
      playlistsByTitle.set(key, list);
    }

    const { topicIdByTitle, created } = await prepareTopics(
      uniqueTopicTitles(entries),
      dryRun
    );

    let updated = 0;
    let skipped = 0;
    let missing = 0;

    const summary: {
      плейлист: string;
      описание: string;
      нови_теми: string;
    }[] = [];

    for (const entry of entries) {
      const matches = playlistsByTitle.get(normalizeTitle(entry.title)) ?? [];

      if (matches.length === 0) {
        missing++;
        console.warn(`  ! Няма плейлист с заглавие "${entry.title}"`);
        continue;
      }

      if (matches.length > 1) {
        console.warn(
          `  ! ${matches.length} документа с заглавие "${entry.title}" — обновявам първия`
        );
      }

      const playlist = matches[0];
      const existingTopicIds = new Set(
        (playlist.topicIds ?? []).filter((id): id is string => !!id)
      );

      const newReferences = entry.topics
        .map((title) => topicIdByTitle.get(normalizeTitle(title)))
        .filter((id): id is string => !!id)
        .filter((id) => !existingTopicIds.has(id))
        .map((id, index) => toReference(id, `${playlist._id}-${index}`));

      const setDescription =
        !hasDescription(playlist.description) && !!entry.description.trim();

      if (!setDescription && newReferences.length === 0) {
        skipped++;
        continue;
      }

      summary.push({
        плейлист: entry.title.slice(0, 50),
        описание: setDescription ? 'да' : 'има',
        нови_теми: newReferences.length ? String(newReferences.length) : '-'
      });

      if (dryRun) {
        updated++;
        continue;
      }

      let patch = client.patch(playlist._id);

      if (setDescription) {
        patch = patch.set({ description: entry.description.trim() });
      }

      if (newReferences.length > 0) {
        patch = patch
          .setIfMissing({ topics: [] })
          .append('topics', newReferences);
      }

      try {
        await patch.commit();
        updated++;
      } catch (error) {
        console.error(`  ❌ ${playlist._id}:`, error);
      }
    }

    console.table(summary);

    console.log(`\nПлейлисти: ${entries.length}`);
    console.log(`  - ${dryRun ? 'за запис' : 'обновени'}: ${updated}`);
    console.log(`  - без промяна: ${skipped}`);
    console.log(`  - без намерен документ: ${missing}`);

    if (created.length > 0) {
      console.log(
        `\n${dryRun ? 'Ще бъдат създадени' : 'Създадени'} теми: ${created.length}`
      );
      console.log(`  ${created.join(', ')}`);
    }
  } catch (error) {
    console.error('❌ Error in setPlaylistEnrichments:', error);
  }
}
