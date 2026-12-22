-- Efface les anciens mots de passe conservés en clair. L'application n'écrit
-- plus dans cette colonne ; les mots de passe hachés ne sont pas modifiés.
UPDATE users SET admin_visible_password = NULL WHERE admin_visible_password IS NOT NULL;
