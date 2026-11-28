import { useState } from "react";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import {
  faChevronLeft,
  faChevronRight,
  faRightFromBracket,
} from "@fortawesome/free-solid-svg-icons";
import { NavLink } from "react-router-dom";

import { ROLE_LABEL, type SessionUser } from "../auth/session";
import { modulosDoUsuario } from "../modules";
import { useRailActionsContext } from "./railActions";

interface NavRailProps {
  user: SessionUser;
  onLogout: () => void;
}

const CHAVE = "rail-expandida";

const iniciais = (nome: string) =>
  nome
    .split(" ")
    .filter(Boolean)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase())
    .join("");

const lerPreferencia = () => {
  try {
    return localStorage.getItem(CHAVE) === "1";
  } catch {
    return false;
  }
};

/**
 * Barra lateral única: no dashboard lista os módulos; dentro de um módulo,
 * mostra as operações dele. A volta ao dashboard é pelo logo da navbar.
 * A aba na borda expande a barra para mostrar os nomes.
 */
export default function NavRail({ user, onLogout }: NavRailProps) {
  const [expandida, setExpandida] = useState(lerPreferencia);
  const { acoes } = useRailActionsContext();

  const nome = user.full_name || user.username;
  const papel = user.is_master ? "Master da plataforma" : user.role ? ROLE_LABEL[user.role] : "Usuário";

  const alternar = () =>
    setExpandida((atual) => {
      try {
        localStorage.setItem(CHAVE, atual ? "0" : "1");
      } catch {
        // Sem persistência: vale só nesta sessão.
      }
      return !atual;
    });

  const modulos = modulosDoUsuario(user);

  return (
    <aside className={`rail${expandida ? " is-expanded" : ""}`} aria-label="Navegação principal">
      <nav className="rail__nav">
        {acoes ? (
          <>
            <div className="rail__item is-active is-static" data-label={acoes.title}>
              <span className="rail__tile">
                <FontAwesomeIcon icon={acoes.icon} />
              </span>
              <span className="rail__label">
                <strong>{acoes.title}</strong>
                {acoes.subtitle && <small>{acoes.subtitle}</small>}
              </span>
            </div>
            <span className="rail__divider" aria-hidden />
            {acoes.items.map((item) => (
              <button
                key={item.id}
                className="rail__item"
                onClick={item.onClick}
                data-label={item.label}
                aria-label={item.label}
              >
                <span className="rail__tile">
                  <FontAwesomeIcon icon={item.icon} />
                </span>
                <span className="rail__label">
                  <strong>{item.label}</strong>
                  {item.description && <small>{item.description}</small>}
                </span>
              </button>
            ))}
            {acoes.footer && <div className="rail__note">{acoes.footer}</div>}
          </>
        ) : (
          modulos.map((m) => (
            <NavLink
              key={m.slug}
              to={m.path}
              className={({ isActive }) => `rail__item${isActive ? " is-active" : ""}`}
              data-label={m.titulo}
              aria-label={m.titulo}
            >
              <span className="rail__tile">
                <FontAwesomeIcon icon={m.icon} />
              </span>
              <span className="rail__label">{m.titulo}</span>
            </NavLink>
          ))
        )}
      </nav>

      <div className="rail__footer">
        <div className="rail__user" title={`${nome} — ${papel}`}>
          <span className="rail__avatar">{iniciais(nome)}</span>
          <span className="rail__label">
            <strong>{nome}</strong>
            <small>{papel}</small>
          </span>
        </div>

        <button className="rail__item is-logout" onClick={onLogout} data-label="Sair" aria-label="Sair">
          <span className="rail__tile is-plain">
            <FontAwesomeIcon icon={faRightFromBracket} />
          </span>
          <span className="rail__label">Sair</span>
        </button>
      </div>

      <button
        className="rail__toggle"
        onClick={alternar}
        aria-label={expandida ? "Recolher menu" : "Expandir menu"}
        aria-expanded={expandida}
        title={expandida ? "Recolher menu" : "Expandir menu"}
      >
        <FontAwesomeIcon icon={expandida ? faChevronLeft : faChevronRight} />
      </button>
    </aside>
  );
}
